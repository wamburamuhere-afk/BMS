<?php
/**
 * tests/test_login_precise_area_cli.php — Login History shows the right area.
 *
 *   php tests/test_login_precise_area_cli.php
 *
 * 1. Boundaries file: 170 districts, 31 regions, names as in the regions table.
 * 2. geoAreaFor(): real towns land in the right district + region (Mwanza and
 *    Geita included — the geoBoundaries ADM1 file mislabels both), shores and
 *    islands snap in, foreign places and bad input give null.
 * 3. isPrivateOrLocalIp() / lookupGeoIP(): only truly private addresses count
 *    as "Local" (no network call is made for them).
 * 4. recordPreciseLocation() saves the named area; geoAreaBackfill() names
 *    old rows — inside a transaction that is rolled back.
 * 5. api/get_login_history.php returns the area, finds it by search and by
 *    country filter; the page's own JS (rendered by PHP, run in Node) shows
 *    district/region first, the map link, and the IP place as "Network".
 */
if (PHP_SAPI !== 'cli') exit;
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/login_history';
$root = dirname(__DIR__);
require_once "$root/roots.php";
require_once "$root/core/session_tracker.php";
require_once "$root/core/geo_area.php";
global $pdo;

$pass = 0; $fail = 0;
function ok(bool $c, string $label): void {
    global $pass, $fail;
    if ($c) { $pass++; echo "  PASS  $label\n"; } else { $fail++; echo "  FAIL  $label\n"; }
}

echo "\n== 1. Boundaries file ==\n";
$data = geoAreaData();
ok(is_array($data) && count($data['districts']) === 170, 'data/geo/tz_admin_areas.json loads with 170 districts');
$regions = array_unique(array_column($data['districts'] ?? [], 'region'));
ok(count($regions) === 31, '31 regions covered');
try {
    $official = $pdo->query("SELECT region_name FROM regions")->fetchAll(PDO::FETCH_COLUMN);
    if ($official) ok(!array_diff($regions, $official), 'every region name is spelled as in the regions table');
} catch (PDOException $e) { echo "  (regions table not present — name check skipped)\n"; }
ok(!array_filter($data['districts'] ?? [], fn($d) => empty($d['bbox']) || empty($d['polys'])), 'every district has an outline and a box');

echo "\n== 2. Naming the area of a position ==\n";
$cases = [
    'Mwanza city'      => [-2.5164, 32.9175, 'Mwanza', 'Nyamagana'],
    'Ilemela'          => [-2.4600, 32.9600, 'Mwanza', 'Ilemela'],
    'Mwanza lake shore'=> [-2.5205, 32.8990, 'Mwanza', 'Nyamagana'],
    'Musoma'           => [-1.4990, 33.8030, 'Mara', 'Musoma Urban'],
    'Tarime'           => [-1.3480, 34.3800, 'Mara', 'Tarime'],
    'Mugumu'           => [-1.8660, 34.6970, 'Mara', 'Serengeti'],
    'Geita town'       => [-2.8700, 32.2300, 'Geita', 'Geita'],
    'Igunga'           => [-4.2830, 33.8830, 'Tabora', 'Igunga'],
    'Dar, Kariakoo'    => [-6.8190, 39.2730, 'Dar es Salaam', 'Ilala'],
    'Dar, Oyster Bay'  => [-6.7790, 39.2930, 'Dar es Salaam', 'Kinondoni'],
    'Moshi'            => [-3.3348, 37.3404, 'Kilimanjaro', 'Moshi Urban'],
    'Arusha'           => [-3.3869, 36.6830, 'Arusha', 'Arusha Urban'],
    'Dodoma'           => [-6.1630, 35.7516, 'Dodoma', 'Dodoma Urban'],
    'Stone Town'       => [-6.1630, 39.1890, 'Mjini Magharibi', 'Mjini'],
    'Chake Chake'      => [-5.2450, 39.7660, 'Pemba South', 'Chake Chake'],
    'Mafia'            => [-7.9140, 39.6670, 'Pwani', 'Mafia'],
    'Tunduma'          => [-9.3000, 32.7700, 'Songwe', 'Tunduma'],
    'Mtwara'           => [-10.2690, 40.1830, 'Mtwara', 'Mtwara Urban'],
    'Kigoma'           => [-4.8770, 29.6270, 'Kigoma', 'Kigoma Urban'],
    'Bukoba'           => [-1.3317, 31.8120, 'Kagera', 'Bukoba Urban'],
];
foreach ($cases as $name => [$lat, $lng, $region, $district]) {
    $a = geoAreaFor($lat, $lng);
    ok(($a['region'] ?? null) === $region && ($a['district'] ?? null) === $district && ($a['country'] ?? null) === 'Tanzania',
       "$name → $district, $region" . ($a ? '' : ' (got nothing)') . ($a && $a['region'] !== $region ? " (got {$a['district']}, {$a['region']})" : ''));
}
ok(geoAreaFor(-1.2864, 36.8172) === null, 'Nairobi → not Tanzania');
ok(geoAreaFor(0.3476, 32.5825) === null, 'Kampala → not Tanzania');
ok(geoAreaFor(95.0, 10.0) === null && geoAreaFor(-6.8, 200.0) === null, 'impossible coordinates → nothing');

echo "\n== 3. Which addresses count as Local ==\n";
foreach (['127.0.0.1', '::1', '10.2.3.4', '172.20.1.1', '172.31.255.1', '192.168.1.5', '100.64.0.9', 'fd00::1', 'not-an-ip'] as $ip) {
    ok(isPrivateOrLocalIp($ip), "$ip is local/private");
}
foreach (['192.30.252.1', '172.32.0.1', '41.59.10.20', '196.249.97.1', '2001:4860:4860::8888'] as $ip) {
    ok(!isPrivateOrLocalIp($ip), "$ip is a real internet address (was " . (str_starts_with($ip, '192.') ? 'wrongly "Local"' : 'fine') . ')');
}
ok((lookupGeoIP('192.168.0.7')['city'] ?? '') === 'Local', 'lookupGeoIP: private address → Local, no network call');
ok(lookupGeoIP('nonsense') === null && lookupGeoIP('') === null, 'lookupGeoIP: invalid/empty address → nothing');

echo "\n== 4. Saving the area ==\n";
$hasCols = (bool)$pdo->query("SHOW COLUMNS FROM user_sessions LIKE 'precise_region'")->fetch();
ok($hasCols, 'user_sessions has precise_country / precise_region / precise_district (migration ran)');
$admin = (int)$pdo->query("SELECT user_id FROM users WHERE is_active = 1 AND role_id = 1 ORDER BY user_id LIMIT 1")->fetchColumn();
$pdo->beginTransaction();
try {
    $ins = $pdo->prepare("INSERT INTO user_sessions (user_id, login_at, ip_address, city, region, country, device_type) VALUES (?, NOW(), '41.59.10.20', 'Dar es Salaam', 'Dar es Salaam Region', 'Tanzania', 'Mobile')");
    $ins->execute([$admin]); $mara = (int)$pdo->lastInsertId();
    $ins->execute([$admin]); $abroad = (int)$pdo->lastInsertId();
    $ins->execute([$admin]); $old = (int)$pdo->lastInsertId();
    $get = $pdo->prepare("SELECT precise_lat, precise_country, precise_region, precise_district FROM user_sessions WHERE id = ?");

    ok(recordPreciseLocation($pdo, $mara, -1.4990, 33.8030, 25), 'recordPreciseLocation saves a Musoma position');
    $get->execute([$mara]); $r = $get->fetch(PDO::FETCH_ASSOC);
    ok($r['precise_region'] === 'Mara' && $r['precise_district'] === 'Musoma Urban' && $r['precise_country'] === 'Tanzania', '… named Musoma Urban, Mara, Tanzania');
    ok(!recordPreciseLocation($pdo, $mara, -6.8, 39.27, 10), 'a second position for the same login is refused (once per login)');
    $get->execute([$mara]); ok($get->fetch(PDO::FETCH_ASSOC)['precise_region'] === 'Mara', '… and the first area stays');

    ok(recordPreciseLocation($pdo, $abroad, -1.2864, 36.8172, 30), 'a Nairobi position is still saved');
    $get->execute([$abroad]); $r = $get->fetch(PDO::FETCH_ASSOC);
    ok($r['precise_country'] === '' && $r['precise_region'] === null, "… marked looked-up, not in Tanzania ('' country, no region)");

    $pdo->prepare("UPDATE user_sessions SET precise_lat = -2.87, precise_lng = 32.23, precise_captured_at = NOW() WHERE id = ?")->execute([$old]);
    $n = geoAreaBackfill($pdo);
    $get->execute([$old]); $r = $get->fetch(PDO::FETCH_ASSOC);
    ok($n >= 1 && $r['precise_region'] === 'Geita' && $r['precise_district'] === 'Geita', 'geoAreaBackfill names an older saved position (Geita)');
    ok(geoAreaBackfill($pdo) === 0, 'geoAreaBackfill run again changes nothing');

    echo "\n== 5. Login History API and page ==\n";
    if (session_status() === PHP_SESSION_NONE) @session_start();
    $_SESSION['user_id'] = $admin; $_SESSION['role_id'] = 1; $_SESSION['is_admin'] = true; $_SESSION['user_lang'] = 'en';
    $api = function (array $get) use ($root) {
        global $pdo;
        $_GET = $get + ['draw' => 1, 'start' => 0, 'length' => 50, 'period' => 'all'];
        ob_start(); include "$root/api/get_login_history.php"; return json_decode((string)ob_get_clean(), true);
    };
    $res = $api(['search' => ['value' => 'Musoma Urban']]);
    $row = null; foreach ($res['data'] ?? [] as $d) if ((int)$d['id'] === $mara) $row = $d;
    ok($row !== null, 'search "Musoma Urban" finds the login');
    ok($row && $row['precise_region'] === 'Mara' && $row['precise_district'] === 'Musoma Urban' && $row['location_source'] === 'precise', '… API returns the named area with source "precise"');
    ok($row && $row['city'] === 'Dar es Salaam', '… and still the IP city (shown as Network)');
    $res = $api(['country' => 'Tanzania', 'location_source' => 'precise']);
    $ids = array_map(fn($d) => (int)$d['id'], $res['data'] ?? []);
    ok(in_array($mara, $ids, true), 'country filter Tanzania + Precise includes the Musoma login');

    // The page's own JS, rendered by PHP, then run in Node on these rows.
    $_GET = [];
    ob_start(); include "$root/app/constant/settings/login_history.php"; $page = (string)ob_get_clean();
    $a = strpos($page, 'function hasArea(r)'); $b = strpos($page, 'function ispLine(r)');
    $fns = ($a !== false && $b > $a) ? substr($page, $a, $b - $a) : '';
    ok(substr_count($fns, 'function ') === 5, 'page has the area display functions');
    $rows = [
        'mara'   => $row ?: [],
        'approx' => ['location_source' => 'approximate', 'city' => 'Dar es Salaam', 'region' => 'Dar es Salaam Region', 'country' => 'Tanzania', 'precise_lat' => null, 'precise_lng' => null, 'precise_region' => ''],
    ];
    $js = $fns . 'const rows=' . json_encode($rows) . ';const out={};for(const k in rows){const r=rows[k];out[k]=[locLine1(r),locLine2(r),networkLine(r),mapLink(r)];}console.log(JSON.stringify(out));';
    $tmp = tempnam(sys_get_temp_dir(), 'lpa') . '.js';
    file_put_contents($tmp, $js);
    $o = json_decode((string)shell_exec('node ' . escapeshellarg($tmp) . ' 2>&1'), true);
    @unlink($tmp);
    ok(($o['mara'][0] ?? '') === 'Musoma Urban' && ($o['mara'][1] ?? '') === 'Mara, Tanzania', 'page shows "Musoma Urban" / "Mara, Tanzania" for the device position');
    ok(strpos($o['mara'][2] ?? '', 'Dar es Salaam') === 0, 'page shows the IP place as the Network line');
    ok(strpos($o['mara'][3] ?? '', 'openstreetmap.org/?mlat=-1.49900&mlon=33.80300') !== false, 'page links the exact spot on a map');
    ok(($o['approx'][0] ?? '') === 'Dar es Salaam' && ($o['approx'][2] ?? 'x') === '' && ($o['approx'][3] ?? 'x') === '', 'an IP-only login shows as before, no Network line, no map link');
} finally {
    $pdo->rollBack();
}

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
