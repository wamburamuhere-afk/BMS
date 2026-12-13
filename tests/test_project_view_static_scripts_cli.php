<?php
/**
 * BMS — Project details page script moved into static, cached files (2026-12-13).
 * Static checks, no MySQL needed — runs in CI.
 *
 * The page's script used to be printed inline on every visit (~750 KB). It now
 * lives in assets/js/project_view/pv_js_01..16.js, which the browser caches;
 * the few values that differ per user, project or language are printed by
 * includes/project_view/pv_js_config_1.php (before scripts 1-11) and
 * pv_js_config_3.php (before scripts 13-16) as PV_CFG / PV_T.
 *
 * Proves:
 *   - all 16 files exist, hold no PHP, and pass node --check (when node is there);
 *   - every PV_CFG.name / PV_T["text"] a script reads is set by a config printed
 *     before that script;
 *   - project_view.php loads the scripts in the old order (1-11, 12, 13-16), with
 *     each config right before its group, and no longer includes the old files;
 *   - each <script src> carries ?v=<file time> so a changed file is fetched again.
 *
 * Run:  php tests/test_project_view_static_scripts_cli.php     Exit 0 = all checks pass.
 */
$root = dirname(__DIR__);
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; if ($c) { $passes++; echo "  \033[32m✅\033[0m $m\n"; } else { $failures++; echo "  \033[31m❌\033[0m $m\n"; } }

echo "\n── Static script files ──\n";
$dir = "$root/assets/js/project_view";
$js = [];
for ($n = 1; $n <= 16; $n++) {
    $f = sprintf('%s/pv_js_%02d.js', $dir, $n);
    $js[$n] = is_file($f) ? (string) file_get_contents($f) : '';
    ok($js[$n] !== '', sprintf('pv_js_%02d.js exists', $n));
    ok(strpos($js[$n], '<?') === false && strpos($js[$n], '?>') === false, sprintf('pv_js_%02d.js holds no PHP', $n));
}
ok(!is_dir("$root/includes/project_view/scripts"), 'old includes/project_view/scripts folder is gone');
$node = trim((string) @shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
    echo "  SKIP  node --check (node not installed)\n";
} else {
    for ($n = 1; $n <= 16; $n++) {
        $out = []; $rc = 0;
        exec('node --check ' . escapeshellarg(sprintf('%s/pv_js_%02d.js', $dir, $n)) . ' 2>&1', $out, $rc);
        ok($rc === 0, sprintf('pv_js_%02d.js passes node --check', $n) . ($rc ? ' — ' . implode(' ', array_slice($out, 0, 3)) : ''));
    }
}

echo "\n── Every value a script reads is set before it ──\n";
$defs = function (string $file): array {
    $s = (string) @file_get_contents($file);
    preg_match_all('/^PV_CFG\.([A-Za-z0-9_]+)\s*=/m', $s, $c);
    preg_match_all('/^PV_T\[("(?:[^"\\\\]|\\\\.)*")\]\s*=/m', $s, $t);
    return ['cfg' => array_flip($c[1]), 't' => array_flip($t[1])];
};
$c1 = $defs("$root/includes/project_view/pv_js_config_1.php");
$c3 = $defs("$root/includes/project_view/pv_js_config_3.php");
ok(count($c1['cfg']) > 0 && count($c1['t']) > 0, 'pv_js_config_1.php sets PV_CFG and PV_T values');
ok(count($c3['cfg']) > 0 && count($c3['t']) > 0, 'pv_js_config_3.php sets PV_CFG and PV_T values');
for ($n = 1; $n <= 16; $n++) {
    $have = $n <= 12 ? $c1 : ['cfg' => $c1['cfg'] + $c3['cfg'], 't' => $c1['t'] + $c3['t']];
    preg_match_all('/PV_CFG\.([A-Za-z0-9_]+)/', $js[$n], $u);
    preg_match_all('/PV_T\[("(?:[^"\\\\]|\\\\.)*")\]/', $js[$n], $v);
    $missing = array_merge(
        array_diff(array_unique($u[1]), array_keys($have['cfg'])),
        array_diff(array_unique($v[1]), array_keys($have['t']))
    );
    ok($missing === [], sprintf('pv_js_%02d.js: every PV_CFG / PV_T value it reads is set', $n) . ($missing ? ' — missing: ' . implode(', ', $missing) : ''));
}

echo "\n── project_view.php loads them in the old order ──\n";
$pv = (string) file_get_contents("$root/app/bms/operations/project_view.php");
ok(strpos($pv, 'project_view/scripts/pv_js_') === false, 'no longer includes the old inline script files');
$p1 = strpos($pv, "pv_js_config_1.php'");
$g1 = strpos($pv, '<?= pvScriptTags(range(1, 11)) ?>');
$g2 = strpos($pv, '<?= pvScriptTags([12]) ?>');
$p3 = strpos($pv, "pv_js_config_3.php'");
$g3 = strpos($pv, '<?= pvScriptTags(range(13, 16)) ?>');
ok($p1 !== false && $g1 !== false && $g2 !== false && $p3 !== false && $g3 !== false, 'config 1, scripts 1-11, script 12, config 3 and scripts 13-16 are all loaded');
ok($p1 < $g1 && $g1 < $g2 && $g2 < $p3 && $p3 < $g3, 'in that order');
ok(strpos($pv, "require_once __DIR__ . '/../../../includes/project_view/pv_scripts.php'") !== false && strpos($pv, "require_once __DIR__ . '/../../../includes/project_view/pv_scripts.php'") < $g1, 'pvScriptTags() is loaded before first use');

echo "\n── Script tags carry the file time ──\n";
if (!function_exists('getUrl')) { function getUrl($p) { return '/' . ltrim($p, '/'); } }
require_once "$root/includes/project_view/pv_scripts.php";
$tags = pvScriptTags([1, 16]);
ok(substr_count($tags, '<script src="') === 2, 'one <script src> per file');
ok(strpos($tags, 'assets/js/project_view/pv_js_01.js?v=' . filemtime("$dir/pv_js_01.js") . '"') !== false, '?v= is the file time (pv_js_01.js)');
ok(strpos($tags, 'assets/js/project_view/pv_js_16.js?v=' . filemtime("$dir/pv_js_16.js") . '"') !== false, '?v= is the file time (pv_js_16.js)');

echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures === 0 ? 0 : 1);
