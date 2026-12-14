<?php
/**
 * BMS — full BMS phone header follows Smart POS (2026-12-13). Static check, no database needed.
 *
 * Proves: on full BMS phones/tablets the top row is the blue bar with logo, company name, date and location;
 * the row under it has ☰ (opens the menu drawer) on the left and only a small EN/SW and Logout on the right,
 * with no help icon; desktop is unchanged (the row is hidden from 992px); Smart POS never prints the row.
 *
 * Run:  php tests/test_bms_phone_header_cli.php      Exit 0 = all checks pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  \033[32m✅\033[0m $m\n"; } else { $failures++; echo "  \033[31m❌\033[0m $m\n"; } }

$h   = file_get_contents("$root/header.php");
$css = file_get_contents("$root/assets/css/bms-sidebar.css");
$nav = file_get_contents("$root/core/nav_layout.php");

echo "\n── 1. Markup (header.php) ──\n";
$start = strpos($h, '<div class="bms-phone-bar">');
ok($start !== false, 'the phone row is printed');
$ifPos = strrpos(substr($h, 0, (int)$start), '<?php if ($__bms_side): ?>');
$topEnd = strpos($h, '<!-- BOTTOM NAVIGATION BAR -->');
ok($ifPos !== false && $start - $ifPos < 600, 'only when the side menu markup is printed ($__bms_side: full BMS, never Smart POS)');
ok($start < $topEnd && $start > strpos($h, '<div class="top-header">'), 'it sits right under the top bar, before the blue menu bar');
$bar = substr($h, $start, $topEnd - $start);
ok(strpos($bar, 'class="bms-pb-menu" data-bms-drawer="open"') !== false, '☰ on the left opens the menu drawer (same handler as before)');
ok(strpos($bar, 'onclick="bmsToggleLang()"') !== false && strpos($bar, 'if ($__bms_org_lang === null)') !== false, 'small EN/SW switch (hidden when the company fixes one language, as elsewhere)');
ok(strpos($bar, "getUrl('logout')") !== false, 'Logout');
ok(strpos($bar, 'helpPanelButton') === false && strpos($bar, 'question-circle') === false, 'no help icon');
ok(substr_count($bar, '<button') + substr_count($bar, '<a ') === 3, 'exactly three controls: ☰, EN/SW, Logout');
ok(strpos($h, '<div class="ms-auto d-flex align-items-center gap-2 gap-md-3 text-white date-location-box">') !== false, 'the top bar still has the date and location');

echo "\n── 2. Styles (assets/css/bms-sidebar.css) ──\n";
$phone = substr($css, strpos($css, '/* ── phone and tablet: top bar as Smart POS'));
ok(strpos($phone, ".bms-phone-bar { display: none; }\n@media screen and (max-width: 991.98px) {") !== false, 'row hidden by default; shown only below 992px (desktop unchanged)');
foreach ([
    'body.bms-layout-side .top-header { background: #0b5ed7 !important;' => 'top bar blue, as Smart POS',
    'body.bms-layout-side .top-header .date-location-box { display: flex !important; }' => 'date and location shown on the top bar',
    'body.bms-layout-side .top-header .bms-sb-burger { display: none !important; }' => '☰ moves from the top bar to the row under it',
    'body.bms-layout-side .bms-phone-bar { display: block; background: #0d6efd;' => 'row under it in the Smart POS menu-bar blue',
] as $needle => $what) ok(strpos($phone, $needle) !== false, "CSS: $what");
// ☰, EN/SW and Logout buttons: shared by Smart BMS and Smart POS, in header.php, phones/tablets only.
$shared = substr($h, strpos($h, '/* Phone/tablet header row (2026-12-14)'), 6000);
ok(strpos($shared, "@media screen and (max-width: 991.98px) {\n    .bms-pb-right { gap: 6px; }") !== false && strpos($shared, 'font-size: .68rem;') !== false, 'CSS: EN/SW and Logout small, phones/tablets only');
ok(strpos($phone, 'body.bms-layout-side .top-header .date-location-box > span.opacity-25 { display: none !important; }') !== false, 'CSS: no stray "|" between the stacked date and location');
// Top row tidy-up: the logo is never cut, the long company name fits (two lines, then …), date and location stacked.
foreach ([
    'body.bms-layout-side .top-header .main-logo { flex: 0 0 auto;' => 'logo keeps its full size',
    'body.bms-layout-side .top-header .container-fluid > a.d-flex { flex: 0 0 auto; margin-right: 0 !important; overflow: visible; }' => 'phones: the logo link is not squeezed or clipped',
    'body.bms-layout-side .top-header .marquee-container { flex: 1 1 0; min-width: 0;' => 'phones: the name takes only the space left',
    '-webkit-line-clamp: 2;' => 'phones: name on up to two lines, then …',
    'animation: none !important;' => 'phones: no scrolling name',
    'flex-direction: column; align-items: flex-end;' => 'date above location on the right',
    'body.bms-layout-side .top-header .container-fluid > a.d-flex { flex: 1 1 0; min-width: 0; }' => 'tablets: name beside the logo ends with …',
] as $needle => $what) ok(strpos($phone, $needle) !== false, "CSS: $what");
$desk = substr($css, strpos($css, '@media screen and (min-width: 992px)'));
$desk = substr($desk, 0, strpos($desk, "\n}\n"));
echo "\n── 2b. Smart BMS desktop: header Design B, two layers (2026-12-14) ──\n";
foreach ([
    'body.bms-layout-side .top-header { background: #0b5ed7 !important;' => 'layer 1 blue',
    'body.bms-layout-side .top-header .date-location-box {' => 'date and location shown',
    'border-radius: 999px;' => 'date and location in one pill',
    'margin: 0 auto 0 0 !important;' => 'the pill sits on the left',
    'padding-right: var(--bms-acct-w, 330px) !important;' => 'nothing runs under the account buttons',
    'body.bms-layout-side .bms-nav-account .btn-outline-light { color: #fff !important;' => 'account buttons white on blue',
    'body.bms-layout-side .bms-nav-account .bms-help-btn { width: 34px; height: 34px;' => 'Help is a round icon',
    'body.bms-layout-side .bms-nav-account .bms-help-btn > .ms-1 { display: none; }' => 'Help label hidden (title and aria-label stay)',
    'body.bms-layout-side .bms-nav-account > li.dropdown { border-left:' => 'thin line before the user',
    'body.bms-layout-side .bms-desk-pagebar {' => 'layer 2: white page strip shown',
    'body.bms-layout-side .bms-desk-title:empty { display: none; }' => 'layer 2: empty title takes no room',
] as $needle => $what) ok(strpos($desk, $needle) !== false, "CSS: $what");
ok(strpos($css, ".bms-desk-pagebar { display: none; }") !== false && strpos($css, ".bms-desk-pagebar { display: none; }") < strpos($css, '@media screen and (min-width: 992px)'), 'CSS: page strip hidden on phones and the top bar layout');
$langBtns = substr_count($h, 'onclick="bmsToggleLang()"');
ok(strpos($h, '<div class="bms-desk-pagebar">') !== false && strpos($h, '<div class="bms-desk-title"></div>') !== false, 'HTML: page strip with title and crumb');
$top = substr($h, strpos($h, '<div class="top-header">'), strpos($h, '<div class="bms-desk-pagebar">') - strpos($h, '<div class="top-header">'));
ok(strpos($top, 'bms-sb-crumb') === false, 'HTML: crumb moved out of the blue bar into the page strip');
$acctHtml = substr($h, strpos($h, "bms-nav-account' : ''"), 1200);
ok(substr_count($acctHtml, 'bmsToggleLang()') === 1 && strpos($acctHtml, '>SW<') === false, 'one language button on desktop (shows the current language only)');
$js = file_get_contents("$root/assets/js/bms-sidebar.js");
ok(strpos($js, "if (ttl) ttl.textContent = hit.label;") !== false, 'JS: page strip title = the open page');
ok(strpos($js, "if (ttl0) ttl0.textContent = (document.title") !== false, 'JS: a page not in the menu shows its own title');
ok(strpos($desk, 'bms-phone-bar') === false && strpos($desk, '#navbarNav { background') === false, 'desktop: no phone row; the sidebar is not recoloured');
$js = file_get_contents("$root/assets/js/bms-sidebar.js");
ok(strpos($js, "body.style.setProperty('--bms-acct-w', (acct.offsetWidth + 8) + 'px')") !== false, 'JS: keeps --bms-acct-w = account buttons width');
ok(strpos($css, 'Nothing here applies unless <body> has .bms-layout-side, which Smart POS never has.') !== false
   && strpos($h, "if (\$__bms_side): ?>\n<link rel=\"stylesheet\" href=\"<?= getUrl('assets/css/bms-sidebar.css') ?>") !== false, 'stylesheet is loaded for full BMS only');

echo "\n── 3. Smart POS ──\n";
ok(strpos($nav, "if (function_exists('posSimpleModeEnabled') && posSimpleModeEnabled()) return 'top';") !== false
   && strpos($nav, 'return !posSimpleModeEnabled();') !== false, 'Smart POS never gets the side menu or bms-sidebar.css (so desktop stays as it is)');
ok(strpos($h, '<body<?= $__bms_side_desk ? \' class="bms-layout-side"\' : ($__bms_pos_body ? \' class="bms-pos"\' : \'\') ?>>') !== false, 'Smart POS <body> has class bms-pos');
$ps = strpos($h, '<div class="bms-mobile-actions d-flex d-lg-none align-items-center w-100">');
ok($ps !== false, 'Smart POS phone row is printed (phones/tablets only: d-lg-none)');
$pos = substr($h, $ps, strpos($h, '<?php endif; ?>', strpos($h, 'bms-pb-logout', $ps)) - $ps);
ok(strpos($pos, '<button type="button" class="bms-pb-menu"') !== false && strpos($pos, '<button type="button" class="bms-pb-menu"') < strpos($pos, 'bms-pb-right'), 'Smart POS phone: ☰ first, on the left');
ok(strpos($pos, 'data-bs-target="#bmsSideMenu"') !== false, 'Smart POS phone: ☰ opens its side menu as before');
ok(strpos($pos, "\$__bell('rdBellM')") !== false && strpos($pos, 'bmsToggleLang();') !== false && strpos($pos, "getUrl('logout')") !== false, 'Smart POS phone: bell (restaurant), EN/SW and Logout on the right');
ok(strpos($pos, 'helpPanelButton') === false, 'Smart POS phone: no help icon in the header');
$sm = substr($h, strpos($h, 'id="bmsSideMenu"'));
ok(preg_match("#getUrl\\('help'\\) \\?>\"><i class=\"bi bi-question-circle\"></i><\\?= t\\('Help'\\) \\?>#", $sm) === 1, 'Smart POS side menu has Help');
foreach ([
    'body.bms-pos .top-header .main-logo { flex: 0 0 auto;' => 'logo full size',
    'body.bms-pos .top-header .marquee-container { flex: 1 1 0; min-width: 0;' => 'name takes the space left',
    'body.bms-pos .top-header .date-location-box {' => 'date above location',
] as $needle => $what) ok(strpos($shared, $needle) !== false, "Smart POS phone top row as Smart BMS: $what");
ok(strpos($h, "helpPanelButton('desktop')") !== false, 'desktop Help button stays');

echo "\n" . ($failures ? "\033[31m$failures failed\033[0m, " : '') . "$passes passed\n";
exit($failures ? 1 : 0);
