<?php
/**
 * tests/test_support_guides_cli.php — BJP's help guides (core/support_guides.php) match the real screens.
 * Every button or field named in a guide must be on the page it points to and have a Swahili name.
 *   php tests/test_support_guides_cli.php        (CLI only; no database needed)
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$root = dirname(__DIR__); chdir($root);
if (!function_exists('t')) { function t($s) { return $GLOBALS['__sw'][$s] ?? $s; } }
require_once "$root/core/help_nav.php"; require_once "$root/core/support_articles.php";
$SW = include "$root/lang/sw.php"; if (!is_array($SW)) $SW = $GLOBALS['translations'] ?? $lang ?? [];
$pass = 0; $fail = 0;
function ok(string $n, bool $c, string $d = ''): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $n\n"; } else { $fail++; echo "  FAIL  $n" . ($d !== '' ? "\n          -> $d" : '') . "\n"; } }

// page → the folder(s) that draw it
$routes = file_get_contents('roots.php'); $dirs = [];
preg_match_all("/define\\('(\\w+)',\\s*(\\w+)\\s*\\.\\s*'([^']+)'\\)/", $routes, $m, PREG_SET_ORDER);
$const = ['ROOT_DIR' => '.']; foreach ($m as $x) if (isset($const[$x[2]])) $const[$x[1]] = $const[$x[2]] . $x[3];
$fileOf = function (string $key) use ($routes, $const): ?string {
    $r = preg_quote(helpNavRoute($key)[0], '~');
    if (!preg_match("~'$r'\\s*=>\\s*(\\w+)\\s*\\.\\s*'([^']+)'~", $routes, $x)) return null;
    return ($const[$x[1]] ?? '?') . $x[2];
};
$src = [];
$folder = function (string $dir) use (&$src): string {
    if (isset($src[$dir])) return $src[$dir];
    $s = ''; foreach (glob("$dir/{,*/}*.php", GLOB_BRACE) as $f) $s .= file_get_contents($f);
    return $src[$dir] = $s;
};
$shell = file_get_contents('header.php') . file_get_contents('includes/settings_admin_nav.php') . file_get_contents('app/constant/settings/users.php') . file_get_contents('app/constant/settings/add_user.php');
$extra = ['rest_tables' => ['app/bms/pos'], 'credit_customers' => ['app/bms/pos']];

$cat = helpNavCatalog(); $cats = supportGuideCategories(); $titles = []; $bad = ['page' => [], 'file' => [], 'label' => [], 'sw' => [], 'lang' => [], 'cat' => [], 'long' => []];
foreach (supportGuides() as $g) {
    [$c, $keys, $ten, $tsw, $ben, $bsw, $sen, $ssw] = $g; $titles[] = $ten;
    if (!isset($cats[$c])) $bad['cat'][] = $ten;
    if ($tsw === '' || $tsw === $ten || $bsw === '' || ($sen === '') !== ($ssw === '')) $bad['lang'][] = $ten;
    foreach ([[$ben, $bsw], [$sen, $ssw]] as [$e, $s]) {
        preg_match_all('/\{(?:nav|ui):[^}]+\}/', $e, $a); preg_match_all('/\{(?:nav|ui):[^}]+\}/', $s, $b);
        sort($a[0]); sort($b[0]); if ($a[0] !== $b[0] || substr_count($e, "\n") !== substr_count($s, "\n")) $bad['lang'][] = "$ten (different steps)";
        if (substr_count($e, "\n") > 9) $bad['long'][] = $ten;
    }
    preg_match_all('/\{nav:(\w+)\}/', $ben . $sen, $n); $use = array_unique(array_merge($keys, $n[1])); $hay = $shell;
    foreach ($use as $k) {
        if (!isset($cat[$k])) { $bad['page'][] = "$ten: $k"; continue; }
        $f = $fileOf($k); if (!$f || !is_file($f)) { $bad['file'][] = "$ten: $k"; continue; }
        foreach (array_merge([dirname($f)], $extra[$k] ?? []) as $d) $hay .= $folder($d);
    }
    preg_match_all('/\{ui:([^{}]+)\}/', $ben . $sen, $u);
    foreach (array_unique($u[1]) as $lab) foreach (explode('|', $lab) as $l) {
        if (!str_contains($hay, "'" . addcslashes($l, "'") . "'") && !str_contains($hay, '"' . $l . '"')) $bad['label'][] = "$ten: $l";
        if (!isset($SW[$l]) && !in_array($l, ['Zoom'], true)) $bad['sw'][] = "$ten: $l";
    }
}
echo "BMS — help guides match the real screens (" . count($titles) . " guides)\n";
ok('every page a guide points to is in the menus', !$bad['page'], implode(' | ', $bad['page']));
ok('...and its file exists', !$bad['file'], implode(' | ', $bad['file']));
ok('every button or field named is on that screen', !$bad['label'], implode(' | ', $bad['label']));
ok('...and has a Swahili name', !$bad['sw'], implode(' | ', $bad['sw']));
ok('English and Swahili have the same steps, links and buttons', !$bad['lang'], implode(' | ', $bad['lang']));
ok('categories known, titles unique, guides short', !$bad['cat'] && !$bad['long'] && count($titles) === count(array_unique($titles)), implode(' | ', $bad['cat'] + $bad['long']));

// The menu paths are the real ones: read header.php and compare every item, group by group.
$menuDiff = function (int $from, int $to, array $ctx, array $dd) use ($cat): array {
    $diff = []; $group = null; $seen = 0;
    $byRoute = []; foreach (array_keys($cat) as $k) $byRoute[implode('?', array_filter(helpNavRoute($k)))] = $k;
    foreach (array_slice(file('header.php'), $from, $to - $from) as $l) {
        if (preg_match('/aria-labelledby="(\w+)"/', $l, $m)) $group = $dd[$m[1]] ?? null;
        if (str_contains($l, '</ul>')) $group = null;
        if ($group === null || str_contains($l, '?view=') || !preg_match("/getUrl\\('([^']+)'\\)[^>]*>(?:\\?([a-z=]+)\")?.*?(?:t\\('([^']+)'\\)|wLabel\\('([^']+)', '([^']+)'\\))/", $l, $m)) continue;
        $key = $byRoute[$m[1] . (!empty($m[2]) && isset($byRoute["$m[1]?$m[2]"]) ? "?$m[2]" : '')] ?? null;
        if ($key === null) { if (!in_array($m[1], ['restaurant', 'shop_online_orders', 'logout'], true)) $diff[] = "$group › {$m[1]} is not in the help menu"; continue; }
        $label = ($m[3] ?? '') !== '' ? $m[3] : $m[!empty($ctx['shop']) ? 5 : 4];
        $hit = false;
        foreach (helpNavMenu($ctx) as $e) {
            if (!isset($e['items']) || helpNavLabel($e['label'], $ctx) !== $group) continue;
            foreach ($e['items'] as $it) if ($it[0] === $key && helpNavLabel($it[2], $ctx) === $label) $hit = true;
        }
        $seen++; if (!$hit) $diff[] = "$group › $label ($key)";
    }
    return [$seen, $diff];
};
$h = file_get_contents('header.php'); $line = fn(string $s, int $off = 0) => substr_count(substr($h, 0, strpos($h, $s, $off)), "\n");
$all = ['admin' => true, 'tenant' => true, 'projects' => true, 'ai' => true, 'sms' => true, 'can' => fn() => true, 'feature' => fn() => true, 't' => fn($x) => $x];
$bms = ['financeDropdown' => 'Finance', 'crmDropdown' => 'CRM', 'salesDropdown' => 'Sales', 'inventoryDropdown' => 'Inventory', 'purchasesDropdown' => 'Procurement',
        'operationsDropdown' => 'Operations', 'communicationDropdown' => 'Comms', 'documentsDropdown' => 'Docs'];
[$n, $d] = $menuDiff($line('aria-labelledby="financeDropdown"'), $line('<!-- User Account'), ['simple' => false, 'shop' => false] + $all, $bms);
ok("Smart BMS: all $n menu items are where the guides say", $n > 60 && !$d, implode(' | ', $d));
[$n, $d] = $menuDiff($line('mega-dropdown-menu" aria-labelledby="reportsDropdown"'), $line("bmsNavMenu(ob_get_clean(), 'reportsDropdown'"), ['simple' => false, 'shop' => false] + $all, ['reportsDropdown' => 'Reports']);
ok("Smart BMS: all $n reports too", $n > 20 && !$d, implode(' | ', $d));
$rAll = array_fill_keys(['take', 'tables', 'online', 'kitchen', 'reserve', 'menu', 'cooking', 'buy', 'credit', 'sales', 'waste', 'addons', 'cookrep'], true);
[$n, $d] = $menuDiff($line('aria-labelledby="rfOrdersDropdown"'), $line('aria-labelledby="coreDropdown"'), ['simple' => true, 'shop' => true, 'restaurant' => ['only' => true] + $rAll] + $all,
    ['rfOrdersDropdown' => 'Orders', 'rfMenuDropdown' => 'Menu', 'rfBuyDropdown' => 'Purchases']);
ok("restaurant: all $n menu items too", $n > 10 && !$d, implode(' | ', $d));
[$n, $d] = $menuDiff($line('aria-labelledby="restaurantDropdown"'), $line('aria-labelledby="simpleShopDropdown"') + 3, ['simple' => true, 'shop' => true, 'restaurant' => ['only' => false] + $rAll] + $all,
    ['restaurantDropdown' => 'Restaurant', 'simpleShopDropdown' => 'Shop']);
ok("shop with a restaurant: all $n menu items too", $n >= 7 && !$d, implode(' | ', $d));

// What each product sees
$tr = fn($s) => $SW[$s] ?? $s;
$ctx = function (string $p, ?array $only = null) use ($tr): array {
    $simple = $p !== 'bms';
    $c = helpPreviewContext($simple ? 'pos' : 'bms', 'admin');
    if (!$simple) { $c['feature'] = fn() => true; $c['projects'] = true; $c['can'] = fn($k) => $k !== 'restaurant_pos'; }
    if ($p === 'rest') $c['restaurant'] = ['only' => true] + array_fill_keys(['take', 'tables', 'online', 'kitchen', 'reserve', 'menu', 'cooking', 'buy', 'credit', 'sales', 'waste', 'addons', 'cookrep'], true);
    if ($only !== null) { $c['admin'] = false; $c['can'] = fn($k) => in_array($k, $only, true); }
    return $c;
};
$see = fn(array $c) => array_values(array_filter(supportGuides(), fn($g) => supportArticleVisible(['page_keys' => $g[1]], $c)));
$b = $see($ctx('bms')); $s = $see($ctx('shop')); $r = $see($ctx('rest'));
$has = fn(array $l, string $c) => (bool)array_filter($l, fn($g) => $g[0] === $c);
ok('Smart BMS sees its own areas and no restaurant guide: ' . count($b), count($b) > 60 && !$has($b, 'rest'));
ok('a shop sees no Smart BMS or restaurant guide: ' . count($s), !$has($s, 'rest') && !$has($s, 'hr') && !$has($s, 'money') && !$has($s, 'inv') && !$has($s, 'proj'), implode(' | ', array_column($s, 2)));
ok('a restaurant sees the restaurant guides: ' . count($r), count(array_filter($r, fn($g) => $g[0] === 'rest')) === count(array_filter(supportGuides(), fn($g) => $g[0] === 'rest')) && !$has($r, 'hr'));
$off = $ctx('bms'); $off['projects'] = false;
ok('Projects switched off: no project guide', !array_filter($see($off), fn($g) => $g[1] === ['projects']));
ok('a person with only leave sees leave, not payroll', array_column(array_filter($see($ctx('bms', ['leaves'])), fn($g) => $g[1]), 2) === ['Apply for leave or approve it']);
$left = [];
foreach ([['bms', $b], ['shop', $s], ['rest', $r]] as [$p, $l]) foreach (['en', 'sw'] as $lg) foreach ($l as $g) {
    $c = ['t' => $lg === 'sw' ? $tr : fn($x) => $x] + $ctx($p);
    $a = supportArticleLocalized(['title_en' => $g[2], 'title_sw' => $g[3], 'body_en' => $g[4], 'body_sw' => $g[5], 'simple_body_en' => $g[6], 'simple_body_sw' => $g[7]], $lg, $p !== 'bms');
    $h = supportRenderBody($a['body'], $c) . supportTitleText($a['title'] . $a['body'], $c);
    if (preg_match('/\{|\}/', $h)) $left[] = "$p $lg {$g[2]}";
}
ok('no placeholder is left on screen in any product or language', !$left, implode(' | ', $left));
foreach (['suppliers' => 'Purchases › Suppliers', 'warehouses' => 'Settings › Shops', 'customers' => 'Customers', 'pos' => 'Orders › Take order', 'credit_customers' => 'Orders › Who Owes Me', 'rest_sales' => 'Reports › Restaurant Sales', 'products' => null, 'dashboard' => 'Dashboard'] as $k => $want)
    ok("restaurant menu: $k → " . ($want ?? 'not in the menu'), helpNavPath($k, $ctx('rest')) === $want, var_export(helpNavPath($k, $ctx('rest')), true));
ok('button in Swahili exactly as on screen', str_contains(supportRenderBody('{ui:New Quotation}', ['t' => $tr] + $ctx('bms')), '<strong>' . htmlspecialchars($tr('New Quotation')) . '</strong>'));
ok('a label cannot inject HTML', !str_contains(supportRenderBody('{ui:<img src=x onerror=1>}', $ctx('bms')), '<img'));
$list = fn(string $p) => supportOrderForProduct(array_map(fn($g) => ['page_keys' => $g[1], 'title' => $g[2], 'views' => $g[1] === ['pos'] ? 999 : 0], $see($ctx($p))), $ctx($p));
$top = fn(string $p) => array_slice(array_column($list($p), 'title'), 0, 5);
ok('Smart BMS starts with its own work, whatever is most read: ' . implode(' | ', $top('bms')), $top('bms')[0] === 'Send an invoice to a customer' && !array_intersect($top('bms'), ['Sell items and give a receipt', 'Hold a sale and finish it later']));
ok('restaurant starts with tables: ' . implode(' | ', $top('rest')), $top('rest')[0] === 'Take an order at a table');
ok('shop starts with selling: ' . implode(' | ', $top('shop')), in_array($top('shop')[0], ['Sell items and give a receipt', 'Start and close a shift'], true));
$find = function (string $q, string $p, string $lg = 'en') use ($see, $ctx, $tr): string {
    $c = ['t' => $lg === 'sw' ? $tr : fn($x) => $x] + $ctx($p); $rows = [];
    foreach ($see($c) as $i => $g) $rows[] = ['id' => $i + 1, 'category_id' => null, 'title_en' => $g[2], 'title_sw' => $g[3], 'body_en' => $g[4], 'body_sw' => $g[5], 'simple_body_en' => $g[6], 'simple_body_sw' => $g[7], 'page_keys' => $g[1], 'is_faq' => 0, 'video_url' => '', 'views' => 0];
    $GLOBALS['__support_published'] = $rows;
    return supportTenantSearch($q, $c, $lg)[0]['title'] ?? '';
};
foreach ([['how do I create a quotation', 'bms', 'en', 'Make a quotation'], ['how to pay supplier', 'bms', 'en', 'Record and pay a supplier bill'], ['how to run payroll', 'bms', 'en', 'Process payroll for the month'],
          ['how do i add new employee', 'bms', 'en', 'Add an employee'], ['project expenses', 'bms', 'en', 'See how much a project has spent'], ['jinsi ya kutengeneza nukuu', 'bms', 'sw', 'Tengeneza nukuu ya bei'],
          ['jinsi ya kuomba likizo', 'bms', 'sw', 'Omba likizo au iidhinishe'], ['how to split a bill', 'rest', 'en', 'Take payment for a table or split the bill'], ['jinsi ya kugawanya bili', 'rest', 'sw', 'Pokea malipo ya meza au gawanya bili'],
          ['zebra unicorn', 'bms', 'en', '']] as [$q, $p, $lg, $want])
    ok("typed \"$q\" ($p) finds \"$want\"", $find($q, $p, $lg) === $want, 'got: ' . $find($q, $p, $lg));
echo "------------------------------------------------------------\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
