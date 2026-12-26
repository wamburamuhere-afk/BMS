<?php
/**
 * scripts/trace_probe_upload.php — TEMPORARY. Who uploaded the test file found on 2026-12-26?
 *
 * uploads/products/6b2964c237aec_1797874882.jpg holds `<?php echo "BMS_EXEC_".(6*7); ?>`, made to
 * see whether the server runs hidden code. It was uploaded on 2026-12-21 at 20:41:22 (EAT).
 * Reads only: every company's products and activity log for that day, and the web server's logs.
 * Database sessions are READ ONLY, so MySQL itself refuses a change.
 * It shows company, user number, part of the address and the browser. Never a person's name, a
 * contact or a password. Run by hand on the server: php scripts/trace_probe_upload.php
 * Not part of the deploy, so nothing it finds reaches the GitHub log. Remove it once answered.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

const PROBE = '6b2964c237aec';
const DAY   = '2026-12-21';
const FROM  = '2026-12-21 20:39:00';   // the upload, two minutes either side
const TO    = '2026-12-21 20:43:30';
const PROGRAM_ENDING = '\\.(php[0-9]*|phtml?|phar|pht|phps|shtml?|cgi)$';

$say = function (string $s): void { echo 'trace: ' . preg_replace('/[^\x20-\x7E]/', '?', $s) . "\n"; };
$ip  = function (?string $a): string {   // half of the address only
    $a = (string)$a;
    if (preg_match('/^(\d+\.\d+)\.\d+\.\d+$/', $a, $m)) return $m[1] . '.x.x';
    return strpos($a, ':') !== false ? implode(':', array_slice(explode(':', $a), 0, 2)) . ':x' : '?';
};
$agent = function (?string $u): string {
    $os = preg_match('/Android|iPhone|iPad|Windows|Macintosh|Linux/i', (string)$u, $m) ? $m[0] : '?';
    $by = preg_match('/curl|python[\w-]*|wget|Go-http-client|okhttp|Dart|Postman\w*|sqlmap|nikto|HeadlessChrome|Edg|OPR|Firefox|Chrome|Safari/i', (string)$u, $m) ? $m[0] : '?';
    return "$by on $os";
};
// Product actions carry the product's name; anything else keeps its first two words only.
$what = function (array $r): string {
    $d = (string)$r['action'];
    if (preg_match('/product/i', $d)) return preg_replace('/\S+@\S+|\d{7,}/', '***', mb_substr($d . ' | ' . $r['description'], 0, 160));
    return preg_replace('/\S+@\S+|\d{4,}/', '***', implode(' ', array_slice(preg_split('/\s+/', $d), 0, 2)));
};

$file = glob(dirname(__DIR__) . '/uploads/products/' . PROBE . '*');
if (!$file) { $say('the test file is not on this site, nothing to look for'); exit(0); }
$say('test file found, modified ' . (new DateTime('@' . filemtime($file[0])))->setTimezone(new DateTimeZone('Africa/Dar_es_Salaam'))->format('Y-m-d H:i:s') . ' EAT');

require_once dirname(__DIR__) . '/core/control_db.php';
require_once dirname(__DIR__) . '/core/tenant_crypto.php';
$s = controlDbSettings();
if (!defined('DB_NAME') && is_file(dirname(__DIR__) . '/includes/config.php')) require_once dirname(__DIR__) . '/includes/config.php';

$places = []; $failed = 0;
if (defined('DB_NAME')) $places[] = ['main system', DB_SERVER, DB_NAME, DB_USERNAME, DB_PASSWORD];
try {
    if (controlDbReady()) foreach (getControlPdo()->query("SELECT * FROM tenants WHERE status != 'deleted' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $t) {
        if (defined('DB_NAME') && $t['db_name'] === DB_NAME) continue;
        $label = "company {$t['id']} ({$t['subdomain']})";
        $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
        if ($pw === null) { $say("$label: could not be opened"); $failed++; continue; }
        $places[] = [$label, $t['db_host'], $t['db_name'], $t['db_username'], $pw];
    }
    $gone = controlDbReady() ? (int)getControlPdo()->query("SELECT COUNT(*) FROM tenants WHERE status = 'deleted'")->fetchColumn() : 0;
    if ($gone) $say("$gone deleted company(ies) cannot be searched");
} catch (Throwable $e) { $say('the list of companies could not be read'); $failed++; }

$hits = 0;
foreach ($places as [$label, $host, $name, $user, $pw]) {
    try {
        $db = new PDO("mysql:host=$host;dbname=$name;charset=utf8mb4", $user, $pw, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec("SET time_zone = '+03:00'"); $db->exec('SET SESSION TRANSACTION READ ONLY');
        $get = function (string $sql, array $a) use ($db): array { $q = $db->prepare($sql); $q->execute($a); return $q->fetchAll(); };

        $suspects = [];
        foreach ($get("SELECT product_id, product_name, status, created_by, updated_by, created_at, updated_at FROM products WHERE image_url LIKE ?", ['%' . PROBE . '%']) as $p) {
            $hits++;
            $say("$label: THE FILE is on product {$p['product_id']} \"{$p['product_name']}\" ({$p['status']}), added by user {$p['created_by']} at {$p['created_at']}, last changed by user {$p['updated_by']} at {$p['updated_at']}");
        }
        foreach ($get("SELECT product_id, created_by, updated_by, created_at, image_url FROM products WHERE image_url REGEXP ?", [PROGRAM_ENDING]) as $p) {
            $hits++;
            $say("$label: PROGRAM FILE recorded as the photo of product {$p['product_id']}: " . basename($p['image_url']) . ", added by user {$p['created_by']} at {$p['created_at']}, last changed by user {$p['updated_by']}");
        }
        foreach ($get("SELECT user_id, action, description, ip_address, user_agent, created_at FROM activity_logs WHERE created_at BETWEEN ? AND ? AND action LIKE '%product%' ORDER BY id", [FROM, TO]) as $r) {
            $hits++; $suspects[(int)$r['user_id']] = true;
            $say("$label: AT THAT TIME {$r['created_at']} user {$r['user_id']} from {$ip($r['ip_address'])} with {$agent($r['user_agent'])}: {$what($r)}");
        }
        foreach (array_keys($suspects) as $uid) {
            $rows = $get("SELECT action, description, ip_address, user_agent, created_at FROM activity_logs WHERE user_id = ? AND created_at BETWEEN ? AND ? ORDER BY id", [$uid, DAY . ' 00:00:00', DAY . ' 23:59:59']);
            $say("$label: user $uid did " . count($rows) . ' logged thing(s) that day' . (count($rows) > 60 ? ', the last 60:' : ':'));
            foreach (array_slice($rows, -60) as $r) $say('    ' . substr($r['created_at'], 11) . " {$ip($r['ip_address'])} {$agent($r['user_agent'])}: {$what($r)}");
        }
    } catch (Throwable $e) { $say("$label: could not be searched (" . ($e instanceof PDOException ? 'database error ' . $e->getCode() : get_class($e)) . ')'); $failed++; }
}
$say(count($places) . " database(s) searched, $hits match(es)" . ($failed ? ", $failed NOT searched" : ''));

// Web server logs. They belong to root, so read through sudo when needed. Whole lines stay here.
$logs = getenv('TRACE_LOG_DIR') ?: '/var/log/apache2';
$cmd = (getenv('TRACE_LOG_DIR') ? '' : 'sudo -n ') . 'find ' . escapeshellarg($logs) . ' -maxdepth 1 -type f -name ' . escapeshellarg('*access*');
exec("$cmd 2>/dev/null", $list, $rc);
if ($rc !== 0 || !$list) { $say('web server logs could not be read'); exit($failed ? 1 : 0); }
sort($list); $first = null; $lines = [];
$want = '(GET|POST|HEAD|PUT) [^ ]*/uploads/[^ ?]*\.(php[0-9]*|phtml?|phar|pht|phps|shtml?|cgi)[/? ]|/uploads/[^ ]*' . PROBE . '|21/Dec/2026:(20:(39|4[0-3])|17:(39|4[0-3])):[0-9]+ [^"]*"POST [^ ]*product';
foreach ($list as $f) {
    $out = [];
    exec((getenv('TRACE_LOG_DIR') ? '' : 'sudo -n ') . 'zgrep -aiE ' . escapeshellarg($want) . ' ' . escapeshellarg($f) . ' 2>/dev/null', $out);
    foreach ($out as $l) $lines[] = [basename($f), $l];
}
$say(count($list) . ' web server log file(s) read, oldest entry kept: ' . (function () use ($list): string {
    $old = null;
    foreach ($list as $f) {
        $o = []; exec((getenv('TRACE_LOG_DIR') ? '' : 'sudo -n ') . 'zcat -f ' . escapeshellarg($f) . ' 2>/dev/null | head -n 1', $o);
        if ($o && preg_match('/\[([^\]]+)\]/', $o[0], $m) && ($t = strtotime($m[1])) && ($old === null || $t < $old)) $old = $t;
    }
    return $old ? gmdate('Y-m-d H:i', $old + 10800) . ' EAT' : 'unknown';
})() . ', ' . count($lines) . ' matching request(s)' . (count($lines) > 80 ? ', first 80 shown' : ''));
foreach (array_slice($lines, 0, 80) as [$f, $l]) {
    if (!preg_match('/(\S+) \S+ (?:"[^"]*"|\S+) \[([^\]]+)\] "(\S+) ([^ "]+)[^"]*" (\d{3}) (\S+)(?: "[^"]*" "([^"]*)")?/', $l, $m)) { $say("  $f: a line in another format"); continue; }
    $say("  $f: {$m[2]} {$ip($m[1])} {$m[3]} " . strtok($m[4], '?') . " -> {$m[5]} ({$m[6]} bytes) " . $agent($m[7] ?? ''));
}
exit($failed ? 1 : 0);
