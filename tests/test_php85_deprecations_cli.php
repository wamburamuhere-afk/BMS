<?php
/**
 * PHP 8.4/8.5 deprecation guard (Sentry, 2026-12-21) — CLI test
 *   php tests/test_php85_deprecations_cli.php
 *
 * Verifies:
 *   1. Every fputcsv / fgetcsv / str_getcsv call in the tracked PHP code passes
 *      the escape argument (PHP 8.4+ warns when it is left to the default,
 *      which will change in a future PHP). Token-based scan, so multi-line
 *      calls and nested brackets are handled.
 *   2. Passing escape: '\\' writes and reads CSV byte-for-byte the same as the
 *      old default — exports and imports are unchanged.
 *   3. header.php never leaves $username null (missing user row / NULL
 *      username), and edit_user.php casts its nullable columns before they
 *      reach htmlspecialchars().
 * No database access.
 */

$root = dirname(__DIR__);
$pass = 0; $fail = 0;
function pass(string $m): void  { global $pass; $pass++; echo "  \033[32m✅\033[0m $m\n"; }
function fail(string $m): void  { global $fail; $fail++; echo "  \033[31m❌\033[0m $m\n"; }
function section(string $t): void { echo "\n\033[1m── $t ──\033[0m\n"; }

/** Calls to $fn names in $src that do not pass the escape argument. */
function csvCallsMissingEscape(string $src): array
{
    $escapePos = ['fputcsv' => 4, 'fgetcsv' => 4, 'str_getcsv' => 3];
    $skip = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
    $tokens = @token_get_all($src);
    $n = count($tokens);
    $bad = [];
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t) || !in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) continue;
        $name = strtolower(ltrim($t[1], '\\'));
        if (!isset($escapePos[$name])) continue;
        $p = $i - 1;
        while ($p >= 0 && is_array($tokens[$p]) && in_array($tokens[$p][0], $skip, true)) $p--;
        if ($p >= 0 && is_array($tokens[$p]) && in_array($tokens[$p][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) continue;
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && in_array($tokens[$j][0], $skip, true)) $j++;
        if ($j >= $n || $tokens[$j] !== '(') continue;
        $depth = 0; $args = 0; $content = false; $last = null; $named = false;
        for ($k = $j; $k < $n; $k++) {
            $tk = $tokens[$k];
            if ($tk === '(' || $tk === '[' || $tk === '{' || (is_array($tk) && in_array($tk[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                if ($k === $j) continue;
            } elseif ($tk === ')' || $tk === ']' || $tk === '}') {
                if (--$depth === 0) break;
            }
            if ($depth === 1) {
                if ($tk === ',') { $args++; $last = ','; continue; }
                if (is_array($tk) && in_array($tk[0], $skip, true)) continue;
                if (is_array($tk) && $tk[0] === T_STRING && strtolower($tk[1]) === 'escape') {
                    $m = $k + 1;
                    while ($m < $n && is_array($tokens[$m]) && $tokens[$m][0] === T_WHITESPACE) $m++;
                    if (($tokens[$m] ?? null) === ':') $named = true;
                }
                if (is_array($tk) && $tk[0] === T_ELLIPSIS) $named = true;
            }
            $content = true; $last = 'x';
        }
        $count = $content ? ($last === ',' ? $args : $args + 1) : 0;
        if (!$named && $count <= $escapePos[$name]) $bad[] = "$name() line {$t[2]}";
    }
    return $bad;
}

// ── 1. Scan ───────────────────────────────────────────────────────────────────
section('1. Every CSV call passes the escape argument');
$files = [];
exec('git -C ' . escapeshellarg($root) . ' ls-files "*.php"', $files);
// This file calls the old form on purpose (section 2 compares old vs new).
$files = array_filter($files, fn($f) => !preg_match('#(^|/)vendor/#', $f) && $f !== 'tests/test_php85_deprecations_cli.php');
if (!$files) { fail('git ls-files returned no PHP files'); }
$scanned = 0; $calls = 0; $missing = [];
foreach ($files as $rel) {
    $src = @file_get_contents("$root/$rel");
    if ($src === false || !preg_match('/\b(fputcsv|fgetcsv|str_getcsv)\s*\(/i', $src)) continue;
    $scanned++;
    $calls += preg_match_all('/\b(fputcsv|fgetcsv|str_getcsv)\s*\(/i', $src);
    foreach (csvCallsMissingEscape($src) as $b) $missing[] = "$rel: $b";
}
$scanned > 0 ? pass("Scanned $scanned files with $calls CSV call(s)") : fail('No CSV calls found to scan');
if ($missing) { fail(count($missing) . ' call(s) without escape:'); foreach ($missing as $m) echo "       $m\n"; }
else pass('No call relies on the default escape');

// The scanner itself must catch a bad call (guards against a scanner that passes everything).
$probe = "<?php\nfputcsv(\$o, [\n 1, [2, 3],\n]);\nfgetcsv(\$h);\nfputcsv(\$o, \$r, escape: '\\\\');\nstr_getcsv(\$s, ',', '\"', '\\\\');\n\$x->fputcsv(\$a);\n";
$hits = csvCallsMissingEscape($probe);
count($hits) === 2 ? pass('Scanner flags bad calls and accepts good ones') : fail('Scanner self-check: expected 2 hits, got ' . count($hits) . ' (' . implode(', ', $hits) . ')');

// ── 2. Same bytes ─────────────────────────────────────────────────────────────
section('2. Explicit escape keeps CSV output and parsing unchanged');
$rows = [['plain', 'has "quote"', 'back\\"slash', "a,b", "two\nlines", null, 12.5, ''], []];
$old = fopen('php://memory', 'w+'); $new = fopen('php://memory', 'w+');
foreach ($rows as $r) { @fputcsv($old, $r); fputcsv($new, $r, escape: '\\'); }
rewind($old); rewind($new);
$a = stream_get_contents($old); $b = stream_get_contents($new);
$a === $b ? pass('fputcsv bytes identical') : fail('fputcsv output differs');
rewind($new); $r1 = []; while (($r = @fgetcsv($new)) !== false) $r1[] = $r;
rewind($new); $r2 = []; while (($r = fgetcsv($new, escape: '\\')) !== false) $r2[] = $r;
$r1 === $r2 ? pass('fgetcsv rows identical') : fail('fgetcsv rows differ');
@str_getcsv('a,"b c",d') === str_getcsv('a,"b c",d', escape: '\\') ? pass('str_getcsv identical') : fail('str_getcsv differs');

// ── 3. Null-safe names ────────────────────────────────────────────────────────
section('3. Null names never reach htmlspecialchars()');
$hdr = (string)@file_get_contents("$root/header.php");
strpos($hdr, "\$username = trim((string)(\$user['username'] ?? ''));") !== false
    ? pass('header.php: username fallback is null-safe') : fail('header.php: username fallback not null-safe');
strpos($hdr, "if (\$username === '') \$username = t('User');") !== false
    ? pass("header.php: final fallback to t('User')") : fail("header.php: no final fallback");
// Same logic as header.php, run for every awkward row shape.
$name = function ($user) {
    $u = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
    if ($u === '') $u = trim((string)($user['username'] ?? ''));
    if ($u === '') $u = 'User';
    return $u;
};
$cases = [
    'missing row'          => [false, 'User'],
    'all NULL'             => [['username' => null, 'first_name' => null, 'last_name' => null], 'User'],
    'username only'        => [['username' => 'jdoe', 'first_name' => null, 'last_name' => ''], 'jdoe'],
    'full name'            => [['username' => 'jdoe', 'first_name' => 'John', 'last_name' => 'Doe'], 'John Doe'],
    'blank names, spaces'  => [['username' => '  ', 'first_name' => ' ', 'last_name' => ''], 'User'],
];
foreach ($cases as $label => [$row, $want]) {
    $got = $name($row);
    ($got === $want && is_string($got)) ? pass("$label → \"$got\"") : fail("$label → \"$got\", expected \"$want\"");
}
$eu = (string)@file_get_contents("$root/app/constant/settings/edit_user.php");
foreach (['username', 'email', 'first_name', 'last_name'] as $col) {
    strpos($eu, "\$$col = (string)(\$user['$col'] ?? '');") !== false
        ? pass("edit_user.php: \$$col cast to string") : fail("edit_user.php: \$$col not cast");
}
strpos($eu, "htmlspecialchars(\$user['username'])") === false
    ? pass('edit_user.php: heading no longer passes raw username') : fail('edit_user.php: heading still passes raw username');

echo "\nPasses:   \033[32m$pass\033[0m\n";
echo "Failures: " . ($fail === 0 ? "\033[32m0\033[0m" : "\033[31m$fail\033[0m") . "\n";
exit($fail > 0 ? 1 : 0);
