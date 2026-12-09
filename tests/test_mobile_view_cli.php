<?php
/**
 * Phone view for plain tables (mobile_view_plan.md).
 *
 * Checks:
 *  1. assets/css/bms-mobile.css: every rule is inside @media screen and (max-width: 767.98px),
 *     so the desktop view and printing cannot change.
 *  2. assets/js/bms-mobile-tables.js does nothing on desktop.
 *  3. header.php and the superadmin header load both files.
 *  4. Every page in $pages has the phone class on the planned table(s).
 *  5. Desktop guard: a changed page keeps every <th>, <td>, id="…" and name="…" it had
 *     on the base branch (origin/main by default; set MOBILE_VIEW_BASE to override).
 *     Fixes may only ADD classes / data-* / ids.
 *
 * Run: php tests/test_mobile_view_cli.php
 */
$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function ok($cond, $label) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label\n"; }
}
$src = function ($f) use ($root) { return (string) @file_get_contents("$root/$f"); };

// ── 1. CSS stays phone-only ────────────────────────────────────────────
$css = preg_replace('~/\*.*?\*/~s', '', $src('assets/css/bms-mobile.css'));
ok(trim($css) !== '', 'bms-mobile.css exists');
$depth = 0; $outside = []; $buf = ''; $blockOk = [];
for ($i = 0, $n = strlen($css); $i < $n; $i++) {
    $ch = $css[$i];
    if ($ch === '{') {
        if ($depth === 0) {
            $sel = trim($buf);
            $blockOk[] = (bool) preg_match('~^@media\s+screen\s+and\s*\(\s*max-width:\s*767\.98px\s*\)$~', $sel);
            if (!end($blockOk)) $outside[] = $sel;
        }
        $depth++; $buf = '';
    } elseif ($ch === '}') {
        $depth--; $buf = '';
    } elseif ($depth === 0) {
        $buf .= $ch;
    }
}
ok($depth === 0, 'bms-mobile.css braces balance');
ok(count($blockOk) > 0 && $outside === [], 'every rule in bms-mobile.css is inside @media screen and (max-width: 767.98px) (screen: printing keeps the desktop table)' . ($outside ? ' — outside: ' . implode(' | ', $outside) : ''));
ok(trim(preg_replace('~@media[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}~s', '', $css)) === '', 'no stray declarations outside the media query');

// ── 2. JS does nothing on desktop ─────────────────────────────────────
$js = $src('assets/js/bms-mobile-tables.js');
ok(strpos($js, "window.matchMedia('screen and (max-width: 767.98px)')") !== false, 'JS uses the same phone breakpoint as the CSS');
ok(preg_match('~function labelTable\(table\) \{\s*if \(!MQ\.matches\) return;~', $js) === 1, 'labelTable() returns at once on desktop');
ok(preg_match('~function labelAll\(root\) \{\s*if \(!MQ\.matches\) return;~', $js) === 1, 'labelAll() returns at once on desktop');
ok(strpos($js, 'if (MQ.matches) { labelAll(document); startObserver(); }') !== false, 'the row observer only starts on a phone');
ok(strpos($js, 'jQuery') === false || strpos($js, 'No jQuery') !== false, 'no jQuery dependency (superadmin pages load it late)');

// ── 3. Loaded by both headers ─────────────────────────────────────────
$hdr = $src('header.php');
ok(strpos($hdr, "assets/css/bms-mobile.css") !== false, 'header.php loads bms-mobile.css');
ok(strpos($hdr, "assets/js/bms-mobile-tables.js") !== false, 'header.php loads bms-mobile-tables.js');
ok(strpos($hdr, "'Actions' => t('Actions')") !== false, 'the translated "Actions" header is known to the JS (window.BMS_T)');
$sa = $src('core/superadmin_ui.php');
ok(strpos($sa, "assets/css/bms-mobile.css") !== false && strpos($sa, "assets/js/bms-mobile-tables.js") !== false, 'superadmin header loads both files');

// ── 4. Pages: planned table → class ───────────────────────────────────
// file => [ [needle that identifies the table tag, class], … ]
$pages = require __DIR__ . '/mobile_view_pages.inc.php';
foreach ($pages as $file => $tables) {
    $s = $src($file);
    ok($s !== '', "$file exists");
    foreach ($tables as $t) {
        [$needle, $cls] = $t;
        $found = false;
        if (preg_match_all('~<table\b(?:\?>|[^>])*>~i', $s, $m)) {
            foreach ($m[0] as $tag) {
                if (strpos($tag, $needle) !== false && strpos($tag, $cls) !== false) { $found = true; break; }
            }
        }
        // JS-built tables: the class sits in a template string next to the needle
        if (!$found && preg_match('~<table[^`\'"]*' . preg_quote($needle, '~') . '[^`\'"]*' . preg_quote($cls, '~') . '|<table[^`\'"]*' . preg_quote($cls, '~') . '[^`\'"]*' . preg_quote($needle, '~') . '~', $s)) $found = true;
        ok($found, "$file: table [$needle] has .$cls");
    }
}

// ── 5. Desktop guard: nothing removed compared with the base branch ──
$base = getenv('MOBILE_VIEW_BASE') ?: 'origin/main';
$haveGit = trim((string) @shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse --verify --quiet ' . escapeshellarg($base) . ' 2>' . (stripos(PHP_OS, 'WIN') === 0 ? 'NUL' : '/dev/null'))) !== '';
if (!$haveGit) {
    echo "  SKIP  desktop guard (base $base not available)\n";
} else {
    $count = function (string $s): array {
        preg_match_all('~(?<=\s)id=["\']([A-Za-z_][\w:.\-\[\]]*)["\']~', $s, $ids); // real HTML attributes only, not JS text like ?id='
        preg_match_all('~(?<=\s)name=["\']([A-Za-z_][\w:.\-\[\]]*)["\']~', $s, $names);
        return [
            'th' => preg_match_all('~<th\b~i', $s),
            'td' => preg_match_all('~<td\b~i', $s),
            'ids' => array_count_values($ids[1]),
            'names' => array_count_values($names[1]),
        ];
    };
    foreach (array_keys($pages) as $file) {
        $old = (string) @shell_exec('git -C ' . escapeshellarg($root) . ' show ' . escapeshellarg("$base:$file") . ' 2>' . (stripos(PHP_OS, 'WIN') === 0 ? 'NUL' : '/dev/null'));
        if ($old === '') { echo "  SKIP  $file not on $base\n"; continue; }
        $a = $count($old); $b = $count($src($file));
        $lostIds = array_keys(array_filter($a['ids'], fn($c, $k) => ($b['ids'][$k] ?? 0) < $c, ARRAY_FILTER_USE_BOTH));
        $lostNames = array_keys(array_filter($a['names'], fn($c, $k) => ($b['names'][$k] ?? 0) < $c, ARRAY_FILTER_USE_BOTH));
        ok($b['th'] >= $a['th'] && $b['td'] >= $a['td'], "$file keeps every <th>/<td> ({$a['th']}/{$a['td']} → {$b['th']}/{$b['td']})");
        ok($lostIds === [], "$file keeps every id" . ($lostIds ? ' — lost: ' . implode(', ', $lostIds) : ''));
        ok($lostNames === [], "$file keeps every form field name" . ($lostNames ? ' — lost: ' . implode(', ', $lostNames) : ''));
    }
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
