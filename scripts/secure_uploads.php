<?php
/**
 * scripts/secure_uploads.php — lock uploads/ and list suspicious files (security.md §19).
 *
 *   php scripts/secure_uploads.php           write/refresh the lock uploads/.htaccess, then list
 *   php scripts/secure_uploads.php --check   list only, change nothing
 *
 * It never deletes, moves or opens for writing any uploaded file. The lock covers every folder
 * below it; folders with their own stricter .htaccess (support/, signatures/) keep it.
 * Run by the deploy on each host. Exit 0 = nothing suspicious, 1 = files listed, 2 = lock not written.
 * BMS_UPLOADS_DIR points a test at another folder.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$dir   = rtrim(getenv('BMS_UPLOADS_DIR') ?: dirname(__DIR__) . '/uploads', '/');
$check = in_array('--check', $argv, true);
if (!is_dir($dir)) { echo "secure_uploads: no uploads folder at $dir\n"; exit(0); }

const BMS_LOCK_BEGIN = '# BEGIN BMS upload lock (scripts/secure_uploads.php)';
const BMS_LOCK_END   = '# END BMS upload lock';
$lock = BMS_LOCK_BEGIN . "\n"
      . "Options -Indexes -ExecCGI\n"
      . "<FilesMatch \"(?i)\\.((php[0-9]*|phtml?|phar|pht|phps|shtml?|cgi)(\\.|$)|(pl|py|jsp|aspx?|sh)$)\">\n"
      . "    Require all denied\n"
      . "</FilesMatch>\n"
      . "RemoveHandler .php .phtml .php5 .phar\n"
      . "RemoveType .php .phtml .php5 .phar\n"
      . BMS_LOCK_END . "\n";
$failed = false;
if (!$check) {
    $file = $dir . '/.htaccess';
    $now  = is_file($file) ? (string)file_get_contents($file) : '';
    $rest = preg_replace('/' . preg_quote(BMS_LOCK_BEGIN, '/') . '.*?' . preg_quote(BMS_LOCK_END, '/') . '\n?/s', '', $now);
    $want = rtrim((string)$rest) === '' ? $lock : rtrim((string)$rest) . "\n\n" . $lock;   // another rule there stays
    if ($want !== $now) {
        $part = $file . '.part';
        $failed = @file_put_contents($part, $want) !== strlen($want) || !@rename($part, $file);
        if ($failed) @unlink($part);
        echo $failed ? "secure_uploads: COULD NOT WRITE $file\n" : "secure_uploads: lock written to $file\n";
    } else {
        echo "secure_uploads: lock already in place\n";
    }
}

// What was matched, so the log shows whether it is real code or a photo's random bytes. The whole
// file is read (up to 20 MB) and "<?php" comes first, so a chance match cannot hide real code.
$pieces = function (string $path): array {
    $body = (string)file_get_contents($path, false, null, 0, 20971520);
    preg_match_all('/<\?php\s.{0,100}/is', $body, $a, PREG_OFFSET_CAPTURE);
    preg_match_all('/<\?=\s*[`$(a-z].{0,100}/is', $body, $b, PREG_OFFSET_CAPTURE);
    $all = array_merge($a[0], $b[0]); $out = [];
    foreach (array_slice($all, 0, 5) as [$text, $at]) $out[] = "at byte $at of " . strlen($body) . ': ' . preg_replace('/[^\x20-\x7E]/', '.', $text);
    if (count($all) > 5) $out[] = '… and ' . (count($all) - 5) . ' more';
    return $out;
};

$found = []; $n = 0; $skipped = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
foreach ($it as $f) {
    if (!$f->isFile() || $f->isLink()) continue;
    $name = $f->getFilename();
    if ($name === '.htaccess' || $f->getSize() === 0) continue;   // empty index.html placeholders are ours
    $n++;
    $rel = substr($f->getPathname(), strlen($dir) + 1);
    if (preg_match('/\.((php\d*|phtml?|phar|pht|phps|shtml?|cgi)(\.|\s|$)|(pl|py|jsp|aspx?|sh|exe|bat|js|html?)$)/i', $name)) { $found[] = [$rel, 'program or web-page ending', []]; continue; }
    if (!$f->isReadable()) { $skipped++; continue; }
    if (preg_match('/\.(jpe?g|jfif|png|gif|webp|bmp|pdf|txt|csv|svg)$/i', $name)) {
        $head = (string)file_get_contents($f->getPathname(), false, null, 0, 262144);
        if (preg_match('/<\?php\s|<\?=\s*[`$(a-z]/i', $head)) $found[] = [$rel, 'program code inside the file', $pieces($f->getPathname())];
    }
}
echo "secure_uploads: $n file(s) checked, " . count($found) . " suspicious" . ($skipped ? ", $skipped not readable" : '') . ". Nothing was deleted.\n";
foreach (array_slice($found, 0, 50) as [$rel, $why, $seen]) {
    echo '  ⚠️  ' . preg_replace('/[^\x20-\x7E]/', '?', $rel) . " — $why\n";
    foreach ($seen as $line) echo "       $line\n";
}
if (count($found) > 50) echo '  … and ' . (count($found) - 50) . " more\n";
exit($failed ? 2 : ($found ? 1 : 0));
