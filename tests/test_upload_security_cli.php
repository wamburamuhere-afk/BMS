<?php
/**
 * tests/test_upload_security_cli.php — uploads can never become running programs (2026-12-26).
 *
 *   A. The gate (core/upload_guard.php): which names and contents are refused, and that every
 *      ordinary business file still passes.
 *   B. The gate over real HTTP multipart requests: JSON for screens, 422 for the phone app, a small
 *      page for plain forms, nested file fields, one bad file among good ones, sql only for backups.
 *   C. Photos (core/photo_upload.php): redrawn, hidden code and EXIF gone, turned upright, made
 *      smaller, see-through kept, huge-pixel files refused, safe delete.
 *   D. scripts/secure_uploads.php: lock written, custom rules kept, suspicious files listed, nothing deleted.
 *      A restored backup ZIP cannot bring a program or an unsafe .htaccess into uploads.
 *   E. Every upload handler in the code is behind the gate and no handler saves under the user's own file name.
 *
 * Rolled back / temp folders only. Exit 0 = all pass.
 */
function bmsMoveUploadedPhoto(string $tmp, string $dest): bool { return copy($tmp, $dest); }   // no real upload in a CLI run
$root = dirname(__DIR__);
require_once "$root/roots.php";
$passes = 0; $failures = 0;
function ok(bool $c, string $m): void { global $passes, $failures; $c ? $passes++ : $failures++; echo $c ? "  ✅ $m\n" : "  ❌ $m\n"; }
function section(string $t): void { echo "\n── $t ──\n"; }
require_once "$root/core/upload_guard.php";
require_once "$root/core/photo_upload.php";

$tmp = sys_get_temp_dir() . '/upsec_' . bin2hex(random_bytes(4)); mkdir($tmp);
$put = function (string $body) use ($tmp): string { $f = $tmp . '/f' . bin2hex(random_bytes(4)); file_put_contents($f, $body); return $f; };
$pic = function (string $type, int $w = 40, int $h = 30) use ($tmp): string {
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 13, 110, 253));
    $f = "$tmp/p" . bin2hex(random_bytes(4)); ('image' . $type)($im, $f); imagedestroy($im); return $f;
};
$code = '<?php echo "HARMLESS-PROOF-" . (6*7); ?>';
$png = $pic('png'); $jpg = $pic('jpeg'); $evilPng = $put(file_get_contents($png) . $code);
$zip = $put("PK\x03\x04" . str_repeat("\0", 60)); $pdf = $put("%PDF-1.4\n%%EOF"); $txt = $put("name,qty\nSukari,5\n");
$doc = $put("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 600));

section('A. The gate');
foreach ([['photo.php', $evilPng], ['photo.PHP', $evilPng], ['photo.php5', $evilPng], ['photo.phtml', $evilPng], ['photo.phar', $evilPng], ['photo.pht', $evilPng],
          ['photo.php.jpg', $jpg], ['photo.php ', $evilPng], ["photo.php\0.jpg", $evilPng], ['.htaccess', $txt], ['a.user.ini', $txt], ['../../x.php', $evilPng], ['page.html', $txt], ['run.js', $txt], ['run.exe', $zip], ['run.sh', $txt], ['noending', $txt],
          ['code.jpg', $put($code)], ['code.pdf', $put($code)], ['code.docx', $put($code)], ['code.csv', $put($code)], ['script.txt', $put("#!/bin/sh\nls")],
          ['a.svg', $put('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')], ['b.svg', $put('<svg onload="x()"></svg>')], ['dump.sql', $txt]] as [$n, $f]) {
    ok(bmsUploadProblem($n, $f) !== null, 'refused: ' . json_encode($n));
}
foreach ([['photo.png', $png], ['PHOTO.JPG', $jpg], ['whatsapp.jpg', $pic('webp')], ['p.gif', $pic('gif')], ['p.bmp', $pic('bmp')], ['blob', $png], ['Bei ya Sukari & Mchele (2).pdf', $pdf], ['Hati – Juma.pdf', $pdf],
          ['m.docx', $zip], ['m.xlsx', $zip], ['m.doc', $doc], ['m.xls', $doc], ['m.pptx', $zip], ['items.csv', $txt], ['note.txt', $txt], ['v1.2.final.pdf', $pdf], ['plan.dwg', $txt], ['all.zip', $zip],
          ['logo.svg', $put('<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><rect width="9" height="9"/></svg>')], ['empty.pdf', $put('')]] as [$n, $f]) {
    $w = bmsUploadProblem($n, $f); ok($w === null, "accepted: $n" . ($w ? " — $w" : ''));
}
ok(bmsUploadProblem('dump.sql', $txt, ['sql']) === null, 'a .sql file passes where the screen allows it (backup restore)');
ok(bmsUploadReadableName('../a b.PDF') === 'a-b.pdf' && bmsUploadReadableName('حقد.pdf') === 'file.pdf', 'readable name keeps only safe characters');

section('B. The gate over HTTP');
file_put_contents("$tmp/router.php", '<?php function t($s){return $s;} require ' . var_export("$root/core/upload_guard.php", true) . '; bmsGuardUploads(); echo json_encode(["success"=>true,"message"=>"handler ran"]);');
$port = random_int(20000, 45000);
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$tmp/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
$post = function (string $path, array $files, array $headers = []) use ($port): array {
    $c = curl_init("http://127.0.0.1:$port$path"); $f = [];
    foreach ($files as $k => [$p, $n]) $f[$k] = new CURLFile($p, 'image/png', $n);
    curl_setopt_array($c, [CURLOPT_POSTFIELDS => $f, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_PROXY => '']);
    $b = (string)curl_exec($c); return [(int)curl_getinfo($c, CURLINFO_HTTP_CODE), $b, json_decode($b, true)];
};
[$s, $b, $j] = $post('/api/create_product.php', ['product_image' => [$evilPng, 'photo.php']]);
ok($s === 200 && ($j['success'] ?? null) === false && str_contains($j['message'], 'photo.php'), 'a screen gets {success:false} with a clear message');
[$s, $b, $j] = $post('/api/mobile/products/create.php', ['product_image' => [$evilPng, 'photo.php']]);
ok($s === 422 && ($j['success'] ?? null) === false, 'the phone app gets 422');
[$s, $b] = $post('/profile', ['avatar' => [$evilPng, 'a"><script>.php']], ['Accept: text/html']);
ok($s === 422 && str_contains($b, 'File not accepted') && !str_contains($b, '<script>'), 'a plain form gets a small page, the file name escaped');
[$s, $b, $j] = $post('/api/x.php', ['a[0]' => [$png, 'ok.png'], 'a[1]' => [$evilPng, 'bad.phtml']]);
ok(($j['success'] ?? null) === false, 'one bad file in a list stops the whole request');
[$s, $b, $j] = $post('/api/x.php', ['d[7][scan]' => [$evilPng, 'bad.php']]);
ok(($j['success'] ?? null) === false, 'a file in a nested field is checked too');
[$s, $b, $j] = $post('/api/x.php', ['a[0]' => [$png, 'ok.png'], 'a[1]' => [$pdf, 'ok.pdf']]);
ok(($j['success'] ?? null) === true, 'good files reach the handler');
ok((($post('/api/backup_actions.php', ['f' => [$txt, 'x.sql']]))[2]['success'] ?? null) === true && (($post('/api/x.php', ['f' => [$txt, 'x.sql']]))[2]['success'] ?? null) === false, '.sql only on backup restore');
proc_terminate($srv); proc_close($srv);

section('C. Photos');
$up = fn(string $p, string $n) => ['name' => $n, 'type' => 'x', 'tmp_name' => $p, 'error' => UPLOAD_ERR_OK, 'size' => filesize($p)];
$made = [];
$refused = function (?array $f) use ($pdo): bool { try { bmsStoreProductPhoto($pdo, $f); return false; } catch (InvalidArgumentException $e) { return true; } };
$pdo->beginTransaction();
try {
    $rel = $made[] = bmsStoreProductPhoto($pdo, $up($evilPng, 'x.php'));
    ok((bool)preg_match('#^uploads/(t\d+/)?products/[0-9a-f]{32}\.png$#', $rel), "server-made name in this company's folder ($rel)");
    ok(!str_contains(file_get_contents("$root/$rel"), 'HARMLESS-PROOF') && @getimagesize("$root/$rel") !== false, 'hidden code is gone and the picture is a picture');
    ok(is_file(dirname("$root/$rel") . '/.htaccess'), 'the folder has its lock');
    $big = $pic('jpeg', 3000, 2000);
    // EXIF: orientation 6 (turned) + a readable marker standing in for a GPS position
    $exif = "Exif\0\0II*\0\x08\0\0\0\x02\0" . "\x0e\x01\x02\0\x0c\0\0\0\x26\0\0\0" . "\x12\x01\x03\0\x01\0\0\0\x06\0\0\0" . "\0\0\0\0" . "GPS-MARKER1\0";
    $raw = file_get_contents($big); $big = $put(substr($raw, 0, 2) . "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . substr($raw, 2));
    $rel = $made[] = bmsStoreProductPhoto($pdo, $up($big, 'phone.jpg')); [$w, $h] = getimagesize("$root/$rel");
    ok($w === 1067 && $h === 1600, "a turned 3000×2000 phone photo is upright and at most 1600 ({$w}×{$h})");
    ok(!str_contains(file_get_contents("$root/$rel"), 'GPS-MARKER1'), 'the hidden photo details (place, phone) are gone');
    foreach (['png', 'webp', 'gif'] as $type) {
        $im = imagecreatetruecolor(20, 20); imagealphablending($im, false); imagesavealpha($im, true);
        $clear = imagecolorallocatealpha($im, 255, 255, 255, 127); imagefill($im, 0, 0, $clear); imagefilledrectangle($im, 5, 5, 14, 14, imagecolorallocate($im, 200, 0, 0));
        if ($type === 'gif') { imagetruecolortopalette($im, false, 8); imagecolortransparent($im, imagecolorat($im, 0, 0)); }
        $f = "$tmp/alpha.$type"; ('image' . $type)($im, $f); bmsRedrawPhoto($f); $o = ('imagecreatefrom' . $type)($f);
        $a = fn($x) => imagecolorsforindex($o, imagecolorat($o, $x, $x));
        ok($a(0)['alpha'] > 100 && $a(10)['alpha'] < 10 && $a(10)['red'] > 150, "$type keeps its see-through background");
    }
    $bomb = file_get_contents($png); $bomb = $put(substr($bomb, 0, 16) . pack('NN', 30000, 30000) . substr($bomb, 24));
    ok($refused($up($bomb, 'b.png')), 'a file that unpacks into a giant picture is refused');
    ok($refused($up($put(file_get_contents($jpg) . str_repeat('x', 2097152)), 'b.jpg')), 'over 2 MB refused');
    ok($refused($up($pdf, 'b.png')) && $refused(['name' => 'x', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0]), 'not a photo / too large for the server: refused with a message');
    ok(bmsStoreProductPhoto($pdo, null) === null && bmsStoreProductPhoto($pdo, ['error' => UPLOAD_ERR_NO_FILE]) === null, 'no photo sent is fine');
    ok(count(glob(dirname("$root/{$made[0]}") . '/*.part')) === 0, 'no half-made files left');

    $pdo->prepare("INSERT INTO products (product_name, sku, image_url) VALUES ('Upload test', ?, ?)")->execute(['UPSEC-' . bin2hex(random_bytes(4)), $made[0]]);
    bmsDeleteProductPhoto($pdo, $made[0]); ok(is_file("$root/{$made[0]}"), 'a photo a product still uses is not deleted');
    bmsDeleteProductPhoto($pdo, $made[1]); ok(!is_file("$root/{$made[1]}"), 'an unused one is deleted');
    foreach (['uploads/products/../../roots.php', 'roots.php', '/etc/passwd', 'uploads/finance/x.pdf'] as $x) bmsDeleteProductPhoto($pdo, $x);
    ok(is_file("$root/roots.php"), 'delete never leaves a products folder');
} finally { $pdo->rollBack(); foreach ($made as $m) if ($m && is_file("$root/$m")) unlink("$root/$m"); }

section('D. Server lock and check');
$u = "$tmp/uploads"; mkdir("$u/products", 0777, true); file_put_contents("$u/.htaccess", "# own rule\n");
file_put_contents("$u/products/ok.png", file_get_contents($png)); file_put_contents("$u/products/old.php", $code); file_put_contents("$u/products/hidden.png", file_get_contents($evilPng));
$run = function (string $arg = '') use ($u, $root): array { exec('BMS_UPLOADS_DIR=' . escapeshellarg($u) . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$root/scripts/secure_uploads.php") . " $arg 2>&1", $o, $c); return [$c, implode("\n", $o)]; };
[$c, $o] = $run('--check'); ok($c === 1 && file_get_contents("$u/.htaccess") === "# own rule\n", '--check changes nothing');
[$c, $o] = $run(); $ht = file_get_contents("$u/.htaccess");
ok(str_contains($ht, '# own rule') && str_contains($ht, 'Require all denied'), 'lock written, own rule kept');
ok(str_contains($o, 'old.php') && str_contains($o, 'hidden.png') && !str_contains($o, 'ok.png') && is_file("$u/products/old.php"), 'the two bad files are listed, the good one is not, nothing deleted');
ok(str_contains($o, 'HARMLESS-PROOF'), 'the log shows the code found inside the picture');
$mix = "$u/products/mixed.jpg"; file_put_contents($mix, "\xFF\xD8" . str_repeat("<?=Q\x91\x02\n::\xFF" . str_repeat("\0", 120), 7) . str_repeat("\0", 300000) . $code);
[$c, $o] = $run('--check'); unlink($mix);
ok(preg_match('/mixed\.jpg[^\n]*\n +at byte \d+ of \d+: <\?php echo "HARMLESS-PROOF/', $o) === 1 && !preg_match('/[\x00-\x09\x0B-\x1F\x91]/', $o), 'real code is shown first, even deep in a file with chance matches; the log stays plain text');
$run(); ok(file_get_contents("$u/.htaccess") === $ht, 'running again changes nothing');

require_once "$root/core/backup.php";
$from = "$tmp/zip"; $to = "$tmp/restored"; mkdir("$from/a", 0777, true); mkdir("$from/b"); mkdir("$from/c"); mkdir("$to/c", 0777, true);
file_put_contents("$from/a/ok.png", file_get_contents($png)); file_put_contents("$from/a/x.php", $code); file_put_contents("$from/a/x.php.jpg", $code); file_put_contents("$from/a/.user.ini", 'auto_prepend_file=ok.png');
file_put_contents("$from/a/.htaccess", "AddHandler application/x-httpd-php .png\n");
$private = "# Support attachments\nRequire all denied\nOptions -Indexes -ExecCGI\n"; file_put_contents("$from/b/.htaccess", $private);
file_put_contents("$from/c/.htaccess", $private); file_put_contents("$to/c/.htaccess", "# stays\n");
$n = bms_restore_uploads($from, $to, '');
ok($n === 2 && is_file("$to/a/ok.png") && !array_filter(['x.php', 'x.php.jpg', '.user.ini', '.htaccess'], fn($x) => is_file("$to/a/$x")), 'restoring a backup ZIP brings the files, never a program or a rule that could run one');
ok(file_get_contents("$to/b/.htaccess") === $private && file_get_contents("$to/c/.htaccess") === "# stays\n", 'a folder lock from the backup is restored, an existing one is not replaced');
mkdir("$to/c2"); bmsEnsureUploadGuard("$to/c2"); unlink("$to/c/.htaccess"); copy("$to/c2/.htaccess", "$from/c/.htaccess"); bms_restore_uploads("$from/c", "$to/c", '');
ok(is_file("$to/c/.htaccess"), "BMS's own standard lock counts as a safe rule");

section('E. Every upload handler');
$roots = file_get_contents("$root/roots.php");
ok(strpos($roots, 'bmsGuardUploads();') > strpos($roots, 'loadLanguage($_SESSION'), 'roots.php runs the gate, after the language is loaded');
$own = ['actions/register_tenant.php' => 'bmsUploadProblem', 'actions/superadmin_support_inbox.php' => 'supportValidateUploads'];
$bad = []; $rawName = []; $count = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($root) + 1);
    if (!str_ends_with($rel, '.php') || preg_match('#^(tests|vendor|uploads|scripts|migrations|scratch|includes/TCPDF|\.git)/#i', $rel)) continue;
    $src = file_get_contents($f->getPathname());
    if (!str_contains($src, '$_FILES')) continue;
    $count++;
    $included = preg_match('#^core/|(_helper|/_[a-z]+)\.php$#', $rel) || $rel === 'app/bms/customer/customer_documents.php';   // loaded by a page that already ran roots.php
    if (isset($own[$rel])) { if (!str_contains($src, $own[$rel])) $bad[] = $rel; }
    elseif (!$included && !str_contains($src, 'roots.php')) $bad[] = $rel;
    if ($rel !== 'api/save_compliance.php' && preg_match('/(time|uniqid)\(\)[^;\n]*(basename\()?\$_FILES\[[^;\n]*\[\'name\'\]\)?;/', $src)) $rawName[] = $rel;
}
ok($count > 70 && !$bad, "$count files read uploads and all are behind the gate" . ($bad ? ': ' . implode(', ', $bad) : ''));
ok(!$rawName, 'none saves under the uploaded name' . ($rawName ? ': ' . implode(', ', $rawName) : ''));
ok(str_contains(file_get_contents("$root/.htaccess"), 'RewriteRule ^uploads/') && str_contains(file_get_contents("$root/.github/workflows/deploy.yml"), 'php scripts/secure_uploads.php || echo'), 'server rule and deploy step present');

exec('rm -rf ' . escapeshellarg($tmp));
echo "\nPasses: $passes\nFailures: $failures\n";
exit($failures > 0 ? 1 : 0);
