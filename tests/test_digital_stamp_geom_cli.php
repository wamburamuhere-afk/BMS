<?php
/**
 * tests/test_digital_stamp_geom_cli.php — Digital Stamp placement geometry.
 *
 * No database. Checks the rules in core/digital_stamp_geom.php, then runs the
 * browser copy (assets/js/digital_stamp_geom.js) on the same cases with Node
 * and requires identical answers, so what the user places on screen is
 * exactly where the server stamps it. The Node part is skipped (not failed)
 * when Node is not installed.
 *
 *   php tests/test_digital_stamp_geom_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../core/digital_stamp_geom.php';

$pass = 0; $fail = 0;
function ok($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }
function near($a, $b, $eps = 0.001) { return abs($a - $b) <= $eps; }

$A4 = [210, 297]; $A4L = [297, 210]; $A3 = [297, 420]; $LET = [215.9, 279.4]; $A6 = [105, 148]; $TINY = [30, 20];

section('page selection');
$pp = fn(...$a) => dstgParsePages(...$a);
ok($pp('all', '', 1, 4)['pages'] === [1, 2, 3, 4], 'all pages');
ok($pp('first', '', 3, 9)['pages'] === [1] && $pp('last', '', 3, 9)['pages'] === [9], 'first / last');
ok($pp('this', '', 3, 9)['pages'] === [3], 'this page');
ok($pp('this', '', 12, 9)['error'] === 'range', 'this page beyond the end: refused');
ok($pp('custom', '1, 3, 5-7', 1, 10)['pages'] === [1, 3, 5, 6, 7], '"1, 3, 5-7"');
ok($pp('custom', ' 7 - 5 ,2,2 , 3', 1, 10)['pages'] === [2, 3, 5, 6, 7], 'spaces, a reversed range and duplicates are tidied');
ok($pp('custom', '1,2,', 1, 10)['pages'] === [1, 2], 'a trailing comma is allowed');
ok($pp('custom', '', 1, 10)['error'] === 'empty', 'empty custom list: refused');
ok($pp('custom', '1,,2', 1, 10)['error'] === 'format' && $pp('custom', 'a-3', 1, 10)['error'] === 'format' && $pp('custom', '1-2-3', 1, 10)['error'] === 'format', 'bad formats refused');
ok($pp('custom', '0,2', 1, 10)['error'] === 'range' && $pp('custom', '8-11', 1, 10)['error'] === 'range', 'page 0 or beyond the end: refused');
ok($pp('custom', '-1', 1, 10)['error'] === 'format', 'negative page: refused');
ok($pp('custom', str_repeat('1,', 250), 1, 10)['error'] === 'format', 'an over-long list: refused');
ok($pp('every', '', 1, 10)['error'] === 'format', 'unknown mode: refused');
ok(count($pp('all', '', 1, 300)['pages']) === 300, '300 pages');

section('placement');
$m = ['anchor' => 'br', 'dx' => 40, 'dy' => 30, 'w' => 40, 'h' => 40, 'rot' => 0];
$r = dstgResolve($m, ...$A4);
ok(near($r['cx'], 170) && near($r['cy'], 267) && $r['scale'] == 1, 'bottom-right corner on A4: 40 mm in, 30 mm up');
$r = dstgResolve($m, ...$A4L);
ok(near($r['cx'], 257) && near($r['cy'], 180), '…same distance from the corner on a landscape page');
$r = dstgResolve($m, ...$A3);
ok(near($r['cx'], 257) && near($r['cy'], 390), '…and on A3');
$a = dstgToAnchor(170, 267, ...$A4);
ok($a === ['anchor' => 'br', 'dx' => 40.0, 'dy' => 30.0], 'centre → nearest corner');
ok(dstgToAnchor(30, 20, ...$A4)['anchor'] === 'tl' && dstgToAnchor(200, 20, ...$A4)['anchor'] === 'tr' && dstgToAnchor(10, 290, ...$A4)['anchor'] === 'bl', 'all four corners');
$r = dstgResolve(['anchor' => 'tl', 'dx' => 2, 'dy' => 2, 'w' => 40, 'h' => 40, 'rot' => 0], ...$A4);
ok(near($r['cx'], 20) && near($r['cy'], 20), 'a stamp half off the page is pulled back inside');
$b = dstgRotBox(40, 20, 10);
ok(near($b['w'], 40 * cos(deg2rad(10)) + 20 * sin(deg2rad(10))), 'tilted box size');
$r = dstgResolve(['anchor' => 'tl', 'dx' => 0, 'dy' => 0, 'w' => 40, 'h' => 20, 'rot' => -10], ...$A4);
ok(near($r['cx'], $b['w'] / 2) && near($r['cy'], $b['h'] / 2), 'a tilted stamp keeps its corners on the page');
$r = dstgResolve(['anchor' => 'br', 'dx' => 10, 'dy' => 10, 'w' => 40, 'h' => 40, 'rot' => 0], ...$TINY);
ok(near($r['scale'], 0.5) && near($r['h'], 20) && near($r['cx'], 20) && near($r['cy'], 10), 'a page smaller than the stamp: the stamp is shrunk to fit');
$r = dstgResolve(['anchor' => 'br', 'dx' => 20, 'dy' => 20, 'w' => 40, 'h' => 40, 'rot' => 0], ...$A6);
ok($r['scale'] == 1, 'A6 still takes a 40 mm stamp at full size');

section('the 9 position buttons');
$p = dstgPreset('br', 40, 40, 0, ...$A4);
ok(near($p['cx'], 210 - 12 - 20) && near($p['cy'], 297 - 12 - 20), 'bottom right: 12 mm from both edges');
$p = dstgPreset('tl', 40, 40, 0, ...$A4);
ok(near($p['cx'], 32) && near($p['cy'], 32), 'top left');
$p = dstgPreset('c', 40, 40, 0, ...$A4);
ok(near($p['cx'], 105) && near($p['cy'], 148.5), 'centre');
$p = dstgPreset('tc', 40, 30, 0, ...$LET);
ok(near($p['cx'], 107.95) && near($p['cy'], 27), 'top centre on Letter');
$p = dstgPreset('mr', 40, 30, 0, ...$A4L);
ok(near($p['cx'], 297 - 32) && near($p['cy'], 105), 'middle right on landscape');
$p = dstgPreset('br', 40, 40, -10, ...$A4); $bb = dstgRotBox(40, 40, -10);
ok(near($p['cx'], 210 - 12 - $bb['w'] / 2), 'tilted stamp: the margin is kept from its tilted corners');
$p = dstgPreset('br', 40, 40, 0, ...$TINY);
ok($p['cx'] <= 30 && $p['cy'] <= 20, 'tiny page: the button still keeps it on the page');

section('ink, pictures, dates');
ok(dstgInkOpacity('normal', 90) === 90 && dstgInkOpacity('light', 90) === 70 && dstgInkOpacity('firm', 90) === 100, 'ink: light / normal / firm');
ok(dstgInkOpacity('light', 60) === 50 && dstgInkOpacity('normal', 300) === 100 && dstgInkOpacity('normal', 'x') === 90, 'ink: limits kept, bad values fall back');
$ip = dstgImagePage(3000, 4000);
ok($ip['pageW'] == 210 && $ip['pageH'] == 297 && near($ip['w'], 210) && near($ip['y'], (297 - 280) / 2), 'portrait photo → portrait A4, fitted, centred');
$ip = dstgImagePage(4000, 3000);
ok($ip['pageW'] == 297 && $ip['pageH'] == 210 && near($ip['h'], 210) && near($ip['x'], (297 - 280) / 2), 'landscape photo → landscape A4');
ok(dstgFormatDate('d/m/Y', 2026, 12, 9) === '09/12/2026' && dstgFormatDate('d M Y', 2026, 3, 1) === '01 Mar 2026' && dstgFormatDate('Y-m-d', 2026, 1, 31) === '2026-01-31', 'date formats');
ok(dstgFormatDate('H:i', 2026, 1, 2) === '02/01/2026', 'unknown date format falls back to d/m/Y');

// ── Same cases through the browser copy ─────────────────────────────────────
section('browser copy gives the same answers');
$cases = [];
foreach ([['this', '', 2, 5], ['all', '', 1, 3], ['custom', ' 7 - 5 ,2,2 , 3', 1, 10], ['custom', '1,,2', 1, 10], ['custom', '0', 1, 10], ['custom', '', 1, 10], ['last', '', 1, 7]] as $c)
    $cases[] = ['fn' => 'parsePages', 'args' => $c, 'php' => dstgParsePages(...$c)];
foreach ([[$A4, 'br', 40, 30, 40, 40, 0], [$A4L, 'tl', 2, 2, 40, 27.25, -3], [$TINY, 'br', 10, 10, 40, 40, 7], [$LET, 'tr', 33.3, 18, 45, 30.65, 10], [$A3, 'bl', 120, 200, 200, 120, -10]] as [$pg, $an, $dx, $dy, $w, $h, $rot]) {
    $mm = ['anchor' => $an, 'dx' => $dx, 'dy' => $dy, 'w' => $w, 'h' => $h, 'rot' => $rot];
    $cases[] = ['fn' => 'resolve', 'args' => [$mm, $pg[0], $pg[1]], 'php' => dstgResolve($mm, $pg[0], $pg[1])];
}
foreach (['tl', 'tc', 'tr', 'ml', 'c', 'mr', 'bl', 'bc', 'br'] as $i => $name) {
    $pg = [$A4, $A4L, $LET, $A6, $TINY, $A3, $A4, $LET, $A4L][$i];
    $args = [$name, 40, 27.25, [-3, 0, 5, -10, 0, 10, 3, -7, 0][$i], $pg[0], $pg[1]];
    $cases[] = ['fn' => 'preset', 'args' => $args, 'php' => dstgPreset(...$args)];
}
foreach ([[170, 267, 210, 297], [10, 290, 210, 297], [148.5, 10, 297, 210]] as $c) $cases[] = ['fn' => 'toAnchor', 'args' => $c, 'php' => dstgToAnchor(...$c)];
foreach ([['light', 90], ['normal', 75], ['firm', 60], ['light', 'x']] as $c) $cases[] = ['fn' => 'inkOpacity', 'args' => $c, 'php' => dstgInkOpacity(...$c)];
foreach ([[3000, 4000], [4000, 3000], [1000, 1000]] as $c) $cases[] = ['fn' => 'imagePage', 'args' => $c, 'php' => dstgImagePage(...$c)];
foreach ([['d/m/Y', 2026, 12, 9], ['d-m-Y', 2026, 1, 5], ['d.m.Y', 2027, 2, 28], ['Y-m-d', 2026, 7, 4], ['d M Y', 2026, 9, 30], ['?', 2026, 1, 2]] as $c)
    $cases[] = ['fn' => 'formatDate', 'args' => $c, 'php' => dstgFormatDate(...$c)];

$node = trim((string)@shell_exec(stripos(PHP_OS, 'WIN') === 0 ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
if ($node === '') {
    echo "  ~ Node is not installed here — browser copy not compared\n";
} else {
    $tmp = tempnam(sys_get_temp_dir(), 'dsg');
    file_put_contents($tmp, json_encode(array_map(fn($c) => ['fn' => $c['fn'], 'args' => $c['args']], $cases)));
    $js = 'const G=require(process.argv[2]);const c=JSON.parse(require("fs").readFileSync(process.argv[3],"utf8"));'
        . 'process.stdout.write(JSON.stringify(c.map(x=>G[x.fn](...x.args))));';
    // The script goes in a file: on Windows escapeshellarg() blanks out quotes.
    $run = $tmp . '.cjs';
    file_put_contents($run, $js);
    $cmd = 'node ' . escapeshellarg($run) . ' ' . escapeshellarg(realpath(__DIR__ . '/../assets/js/digital_stamp_geom.js')) . ' ' . escapeshellarg($tmp);
    $out = json_decode((string)shell_exec($cmd), true);
    @unlink($tmp); @unlink($run);
    ok(is_array($out) && count($out) === count($cases), 'browser copy ran on all ' . count($cases) . ' cases');
    $same = static function ($a, $b) use (&$same): bool {
        if (is_array($a) && is_array($b)) {
            if (array_keys($a) !== array_keys($b)) return false;
            foreach ($a as $k => $v) if (!$same($v, $b[$k])) return false;
            return true;
        }
        if (is_numeric($a) && is_numeric($b)) return abs($a - $b) < 0.0002;
        return $a === $b;
    };
    $diff = [];
    foreach ($cases as $i => $c) if (!$same($c['php'], $out[$i] ?? null)) $diff[] = $c['fn'] . ' ' . json_encode($c['args']) . ' php=' . json_encode($c['php']) . ' js=' . json_encode($out[$i] ?? null);
    ok($diff === [], 'identical answers' . ($diff ? ":\n      " . implode("\n      ", $diff) : ''));
}

echo "\n" . str_repeat('=', 50) . "\n";
echo $fail === 0 ? "\u{2705} All $pass checks passed\n" : "\u{274C} $fail failed, $pass passed\n";
exit($fail === 0 ? 0 : 1);
