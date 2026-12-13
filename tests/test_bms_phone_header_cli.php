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
    'font-size: .68rem;' => 'EN/SW and Logout small',
] as $needle => $what) ok(strpos($phone, $needle) !== false, "CSS: $what");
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
ok(strpos($desk, 'bms-phone-bar') === false && strpos($desk, '#0b5ed7') === false, 'desktop block untouched');
ok(strpos($css, 'Nothing here applies unless <body> has .bms-layout-side, which Smart POS never has.') !== false
   && strpos($h, "if (\$__bms_side): ?>\n<link rel=\"stylesheet\" href=\"<?= getUrl('assets/css/bms-sidebar.css') ?>") !== false, 'stylesheet is loaded for full BMS only');

echo "\n── 3. Smart POS untouched ──\n";
ok(strpos($nav, "if (function_exists('posSimpleModeEnabled') && posSimpleModeEnabled()) return 'top';") !== false
   && strpos($nav, 'return !posSimpleModeEnabled();') !== false, 'Smart POS never gets the side menu, so never the new row');
$pos = substr($h, strpos($h, '<div class="bms-mobile-actions d-flex d-lg-none align-items-center gap-1 ms-auto">'), 1200);
ok(strpos($pos, "helpPanelButton('mobile');") !== false && strpos($pos, 'bmsToggleLang();') !== false && strpos($pos, 'data-bs-target="#bmsSideMenu"') !== false,
   'Smart POS phone row (help, EN, ☰) as before');

echo "\n" . ($failures ? "\033[31m$failures failed\033[0m, " : '') . "$passes passed\n";
exit($failures ? 1 : 0);
