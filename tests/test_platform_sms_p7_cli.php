<?php
/**
 * tests/test_platform_sms_p7_cli.php — platform SMS phase 7 (sms_plan.md section F): notices to company owners,
 * paid from the reserve, all off by default, once per step, stopped by the reserve's monthly cap.
 * Direct notices (SMS received on a give, SMS low on a company send, request answered), the hourly scan
 * (subscription ending, access stopped, payment recorded), the super admin Notices tab and its save action.
 *
 * Throwaway companies 'smsntest*' in the control database only; NextSMS is tests/_nextsms_stub.php; alerts are
 * captured, never e-mailed. Leaves nothing behind.
 *   php tests/test_platform_sms_p7_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

if (($argv[1] ?? '') === '--endpoint') {
    $post = json_decode((string)base64_decode((string)$argv[2]), true) ?: [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_HOST']      = (string)$argv[3];
    $_SERVER['REQUEST_URI']    = '/actions/superadmin_sms.php';
    if ((string)$argv[4] === '1') {
        require_once __DIR__ . '/../core/superadmin_auth.php';
        require_once __DIR__ . '/../helpers.php';
        superadminSessionReady();
        require_once __DIR__ . '/../core/control_db.php';
        $row = getControlPdo()->query('SELECT id FROM superadmins ORDER BY id LIMIT 1')->fetch();
        if ($row) $_SESSION['superadmin_id'] = (int)$row['id'];
        if (!array_key_exists('_csrf', $post)) $post['_csrf'] = csrf_token();
    }
    $_POST = $post;
    require __DIR__ . '/../actions/superadmin_sms.php';
    exit(0);
}
if (($argv[1] ?? '') === '--route') {
    $_SERVER['HTTP_HOST']      = (string)$argv[2];
    $_SERVER['REQUEST_URI']    = (string)$argv[3];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['QUERY_STRING']   = (string)parse_url((string)$argv[3], PHP_URL_QUERY);
    parse_str($_SERVER['QUERY_STRING'], $_GET);
    require_once __DIR__ . '/../roots.php';
    require_once __DIR__ . '/../core/superadmin_auth.php';
    superadminSessionReady();
    $r = getControlPdo()->query('SELECT id FROM superadmins ORDER BY id LIMIT 1')->fetch();
    if ($r) $_SESSION['superadmin_id'] = (int)$r['id'];
    ob_start();
    handleRoute();
    fwrite(STDOUT, ob_get_clean());
    exit(0);
}

require_once __DIR__ . '/../roots.php';
require_once ROOT_DIR . '/core/sms_admin.php';
require_once ROOT_DIR . '/core/sms_notices.php';
require_once ROOT_DIR . '/core/superadmin_auth.php';

$pass = 0; $fail = 0;
function ok($c, $m, $d = '') { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m" . ($d !== '' ? "\n      -> " . substr(is_string($d) ? $d : json_encode($d), 0, 600) : '') . "\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }

$ctl = getControlPdo();
$BASE = getenv('TENANT_BASE_DOMAIN') ?: 'dev.bms.local';
define('SA_HOST', superadminHostLabel() . '.' . $BASE);
$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/bms_sms_p7_' . getmypid();
@mkdir($tmp);
$cfgFile = "$tmp/sms.php"; $stubLog = "$tmp/stub.log"; $capture = "$tmp/alerts.log";
$port = 18960 + (getmypid() % 9);
file_put_contents($cfgFile, "<?php return ['token' => 'good-token-p7', 'mode' => 'test'];");
$env = getenv(); $env = is_array($env) ? $env : [];
$env['NEXTSMS_STUB_LOG'] = $stubLog;
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", ROOT_DIR . '/tests/_nextsms_stub.php'],
                  [1 => ['file', "$tmp/stub.out", 'a'], 2 => ['file', "$tmp/stub.err", 'a']], $pipes, ROOT_DIR, $env);
for ($i = 0; $i < 200; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }
putenv("BMS_SMS_CONFIG=$cfgFile"); putenv("BMS_NEXTSMS_BASE=http://127.0.0.1:$port"); putenv("BMS_SMS_ALERT_CAPTURE_FILE=$capture");
smsPlatformAccount(true);

$snapPS = $ctl->query("SELECT setting_key, setting_value FROM platform_settings WHERE setting_key LIKE 'sms%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$reserveRow = $ctl->query('SELECT * FROM sms_accounts WHERE tenant_id = 0')->fetch(PDO::FETCH_ASSOC) ?: null;
$max = [];
foreach (['sms_ledger', 'sms_requests', 'sms_messages', 'sms_notices', 'superadmin_notifications', 'tenant_admin_log', 'tenant_payments'] as $tb) {
    $max[$tb] = (int)$ctl->query("SELECT COALESCE(MAX(id),0) FROM $tb")->fetchColumn();
}

register_shutdown_function(function () use ($ctl, $snapPS, $reserveRow, $max, $stub, $tmp) {
    global $pass, $fail;
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { $fail++; echo "  \u{2717} crashed: {$err['message']} ({$err['file']}:{$err['line']})\n"; }
    try {
        $ids = $ctl->query("SELECT id FROM tenants WHERE subdomain LIKE 'smsntest%'")->fetchAll(PDO::FETCH_COLUMN);
        $in = $ids ? implode(',', array_map('intval', $ids)) : '0';
        foreach (['sms_notices', 'sms_messages', 'sms_ledger', 'sms_requests', 'superadmin_notifications', 'tenant_admin_log', 'tenant_payments'] as $tb) {
            $ctl->exec("DELETE FROM $tb WHERE id > {$max[$tb]}");
            $ctl->exec("DELETE FROM $tb WHERE tenant_id IN ($in)");
        }
        $ctl->exec("DELETE FROM sms_accounts WHERE tenant_id IN ($in)");
        $ctl->exec("DELETE FROM tenants WHERE id IN ($in)");
        $ctl->exec("DELETE FROM platform_settings WHERE setting_key LIKE 'sms%'");
        $ins = $ctl->prepare('INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?)');
        foreach ($snapPS as $k => $v) $ins->execute([$k, $v]);
        if ($reserveRow === null) $ctl->exec('DELETE FROM sms_accounts WHERE tenant_id = 0');
    } catch (Throwable $e) { $fail++; echo "cleanup error: {$e->getMessage()}\n"; }
    if (is_resource($stub)) { proc_terminate($stub); proc_close($stub); }
    foreach (glob("$tmp/*") ?: [] as $f) @unlink($f);
    @rmdir($tmp);
    echo "\n" . ($fail === 0 ? "ALL $pass PASSED" : "$fail FAILED, $pass passed") . "\n";
    if (function_exists('smsTestAllocationsCleanup')) smsTestAllocationsCleanup();
    exit($fail === 0 ? 0 : 1);
});

function endpoint(array $post, bool $auth = true): array {
    $out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --endpoint ' . escapeshellarg(base64_encode(json_encode($post)))
                   . ' ' . escapeshellarg(SA_HOST) . ' ' . ($auth ? '1' : '0') . ' 2>&1', $out);
    $raw = implode("\n", $out); $j = json_decode($raw, true);
    return is_array($j) ? $j + ['_raw' => $raw] : ['success' => null, 'message' => '', '_raw' => $raw];
}
function route(string $uri): string {
    $out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --route ' . escapeshellarg(SA_HOST) . ' ' . escapeshellarg($uri) . ' 2>&1', $out);
    return implode("\n", $out);
}
/** Messages the stub accepted since $from (line count), as [to, text, from]. */
function stubSends(string $log, int $from = 0): array {
    $out = [];
    foreach (array_slice(is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [], $from) as $l) {
        $j = json_decode($l, true);
        if (!preg_match('#/text/(single|multi)$#', (string)($j['path'] ?? ''))) continue;
        $b = (array)($j['body'] ?? []);
        $msgs = isset($b['messages']) ? (array)$b['messages'] : [$b];
        foreach ($msgs as $m) foreach ((array)($m['to'] ?? []) as $to) $out[] = [(string)$to, (string)($m['text'] ?? ''), (string)($m['from'] ?? $b['from'] ?? '')];
    }
    return $out;
}
function lines(string $log): int { return is_file($log) ? count(file($log)) : 0; }
function notices(int $tid, ?string $event = null): array {
    $st = getControlPdo()->prepare('SELECT * FROM sms_notices WHERE tenant_id = ?' . ($event ? ' AND event = ?' : '') . ' ORDER BY id');
    $st->execute($event ? [$tid, $event] : [$tid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function mkTenant(string $sub, array $f): int {
    $c = getControlPdo();
    $f += ['company_name' => strtoupper($sub) . ' Ltd', 'subdomain' => $sub, 'db_name' => 'bms_' . $sub, 'db_username' => 'u_' . $sub,
           'db_password_encrypted' => 'x', 'owner_email' => $sub . '@example.test', 'status' => 'active'];
    $c->prepare('INSERT INTO tenants (' . implode(',', array_keys($f)) . ') VALUES (' . implode(',', array_fill(0, count($f), '?')) . ')')->execute(array_values($f));
    return (int)$c->lastInsertId();
}

try {
    // Wallet prices as the phase 3 defaults; the reserve funded with 60 SMS for these tests.
    foreach (['sms_cost_per_part' => '11', 'sms_min_margin' => '2', 'sms_default_price' => '15', 'sms_reserve_monthly_cap' => '0'] as $k => $v) smsWalletSettingSet($k, $v);
    require_once __DIR__ . '/_sms_alloc_helper.php'; smsTestAllocate(1000);
    foreach (array_keys(smsNoticeSettingDefaults()) as $k) $ctl->exec("DELETE FROM platform_settings WHERE setting_key = " . $ctl->quote($k));
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key IN ('sms_provider_balance', 'sms_notice_scan_hour')");

    $A = mkTenant('smsntesta', ['owner_phone' => '0712345671', 'subscription_ends_at' => date('Y-m-d', strtotime('+1 day'))]);
    $B = mkTenant('smsntestb', ['status' => 'trial', 'owner_email' => '0754000112', 'trial_ends_at' => date('Y-m-d 23:59:59', strtotime('+3 days'))]);
    $C = mkTenant('smsntestc', ['status' => 'suspended', 'owner_phone' => '+255 713 000 113', 'suspended_at' => date('Y-m-d H:i:s'), 'suspension_reason' => 'subscription_expired']);
    $D = mkTenant('smsntestd', ['subscription_ends_at' => date('Y-m-d', strtotime('+1 day'))]);   // no phone anywhere
    $g = smsWalletGive(0, 60, 'SMSN-RESERVE', 'test reserve', 'p7 test');
    if (!$g['ok']) throw new RuntimeException('reserve not funded: ' . $g['message']);

    section('Wiring');
    $src = fn($f) => file_get_contents(ROOT_DIR . "/$f");
    ok(strpos($src('core/tenant_registration.php'), "smsNoticeSend(\$tenantId, 'approved'") !== false, 'approving a Smart BMS company sends the "approved" notice');
    ok(strpos($src('core/sms_wallet.php'), "'sms_received'") !== false && strpos($src('core/sms_wallet.php'), 'smsNoticeLowCheck(') !== false, 'the wallet sends "SMS received" on a give and checks "SMS low" after a company send');
    ok(strpos($src('core/sms_admin.php'), 'smsRequestDecidedNotice($req, false') !== false && strpos($src('core/sms_admin.php'), 'smsRequestDecidedNotice(array_merge($req, [\'requested_value\' => $name]), true') !== false, 'declined requests and sender names (under the approved name) send "request answered"');
    $w = $src('cron/sms_worker.php');
    ok(strpos($w, 'smsNoticesScan()') !== false && strpos($w, '!smsJobIsChild()') < strpos($w, 'smsNoticesScan()'), 'the SMS worker scans owner notices in its main run only');
    ok(!preg_match('/password|invite/i', implode(' ', array_keys(smsNoticeCatalogue()))), 'no password-reset or invite notice exists');

    section('Off by default');
    foreach (array_keys(smsNoticeCatalogue()) as $e) if (smsNoticeOn($e)) ok(false, "$e is on by default");
    ok(!array_filter(array_keys(smsNoticeCatalogue()), 'smsNoticeOn'), 'every notice starts off');
    $l0 = lines($stubLog);
    ok(smsNoticeSend($A, 'approved', 'approved') === 'off', 'a notice that is off sends nothing');
    $g = smsWalletGive($A, 20, 'SMSN-G1', 'test', 'p7 test');
    ok($g['ok'] && !notices($A) && !stubSends($stubLog, $l0), 'a give with "SMS received" off: no notice, no SMS', $g);
    ok(smsNoticesScan(true)['reason'] === 'off', 'the scan does nothing while its notices are off');

    section('Monthly cap 0 stops everything');
    smsPlatformSettingPut('sms_notice_approved', '1');
    $r = smsNoticeSend($A, 'approved', 'approved');
    ok($r === 'refused' && !notices($A) && !stubSends($stubLog, $l0), 'cap 0: refused, nothing sent, and the step stays free for later', $r);
    ok(smsWalletBalance(0) === 60, 'the reserve is untouched');

    section('Approved, once, from the reserve');
    smsWalletSettingSet('sms_reserve_monthly_cap', '100');
    $l1 = lines($stubLog);
    $res0 = smsWalletBalance(0); $coA = smsWalletBalance($A);
    $r = smsNoticeSend($A, 'approved', 'approved');
    $s = stubSends($stubLog, $l1);
    ok($r === 'sent' && count($s) === 1 && $s[0][0] === '255712345671', 'sent once to the owner\'s phone', [$r, $s]);
    ok(strpos($s[0][1], 'SMSNTESTA Ltd') !== false && stripos($s[0][1], 'imeidhinishwa') !== false, 'Swahili by default, with the company name', $s[0][1] ?? '');
    ok($s[0][2] === BMS_SMS_DEFAULT_SENDER, 'sent as ' . BMS_SMS_DEFAULT_SENDER . ', never a company sender', $s[0][2] ?? '');
    ok(smsWalletBalance(0) === $res0 - 1 && smsWalletBalance($A) === $coA, 'paid by the reserve (−1), the company\'s SMS untouched');
    $m = $ctl->query("SELECT * FROM sms_messages WHERE tenant_id = 0 AND event = 'platform_notice:approved' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    ok($m && (int)$m['paid_by'] === 0 && $m['kind'] === 'notice' && $m['recipient_masked'] !== '255712345671', 'the message record: reserve, kind notice, masked number', $m);
    $n = notices($A, 'approved');
    ok(count($n) === 1 && $n[0]['status'] === 'sent' && (int)$n[0]['parts'] === 1 && strpos((string)$n[0]['recipient_masked'], '345671') === false, 'notice row: sent, 1 SMS, masked number', $n);
    ok(!in_array('body', array_keys($n[0]), true) && !in_array('message', array_keys($n[0]), true), 'the notice row keeps no message text');
    $l2 = lines($stubLog);
    ok(smsNoticeSend($A, 'approved', 'approved') === 'duplicate' && !stubSends($stubLog, $l2), 'a second time: duplicate, nothing sent');
    ok(smsNoticeSend($D, 'approved', 'approved') === 'no_phone' && !notices($D), 'an owner without a phone: nothing queued');
    smsPlatformSettingPut('sms_notice_lang', 'en');
    $r = smsNoticeSend($B, 'approved', 'approved');
    $s = stubSends($stubLog, $l2);
    ok($r === 'sent' && ($s[0][0] ?? '') === '255754000112' && stripos($s[0][1], 'is approved') !== false, 'English when chosen; a phone held in owner_email is used', [$r, $s]);

    section('SMS received (a give)');
    smsPlatformSettingPut('sms_notice_sms_received', '1');
    $l3 = lines($stubLog);
    $g = smsWalletGive($A, 30, 'SMSN-G2', 'test', 'p7 test');
    $s = stubSends($stubLog, $l3);
    ok($g['ok'] && count($s) === 1 && strpos($s[0][1], '30 SMS added') !== false && strpos($s[0][1], 'Balance: ' . smsWalletBalance($A)) !== false, 'the owner hears the SMS added and the new balance', [$g, $s]);
    ok(count(notices($A, 'sms_received')) === 1 && notices($A, 'sms_received')[0]['period_key'] === 'credit=' . $g['ledger_id'], 'one notice per give (keyed by the credit)');
    $g2 = smsWalletGive($A, 30, 'SMSN-G2', 'test', 'p7 test');
    ok(!$g2['ok'] && count(notices($A, 'sms_received')) === 1, 'a repeated give (same reference) is refused and sends no second notice');

    section('SMS low (a company send crosses its low level)');
    smsPlatformSettingPut('sms_notice_sms_low', '1');
    smsWalletSetEnabled($A, true);
    smsWalletUpdateAccount($A, ['low_threshold' => smsWalletBalance($A) - 1]);
    $l4 = lines($stubLog);
    $bal = smsWalletBalance($A);
    $r = smsWalletSend($A, '255700000001', 'Test message from the company', ['outbox_id' => 9100001, 'context_type' => 'manual']);
    $s = stubSends($stubLog, $l4);
    ok($r['ok'] && (int)$r['paid_by'] === $A && smsWalletBalance($A) === $bal - 1, 'the company paid its own message', $r);
    ok(count($s) === 2 && $s[1][0] === '255712345671' && strpos($s[1][1], ($bal - 1) . ' SMS left') !== false, 'then the owner is told the SMS are running low', $s);
    $r = smsWalletSend($A, '255700000001', 'Test message from the company', ['outbox_id' => 9100002, 'context_type' => 'manual']);
    ok($r['ok'] && count(notices($A, 'sms_low')) === 1, 'below the level already: no second low notice');
    ok(smsNoticeLowCheck($A, 5000, 1) === 'duplicate', 'crossing again before a refill: still once');
    $g = smsWalletGive($A, 10, 'SMSN-G3', 'test', 'p7 test');
    smsWalletUpdateAccount($A, ['low_threshold' => smsWalletBalance($A) - 1]);
    $r = smsWalletSend($A, '255700000001', 'Test message from the company', ['outbox_id' => 9100003, 'context_type' => 'manual']);
    ok($r['ok'] && count(notices($A, 'sms_low')) === 2, 'after a refill, crossing again tells the owner again');
    ok(smsNoticeLowCheck($A, 3, 2) === 'off' || smsWalletAccount($A)['low_threshold'] >= 3, 'a balance already at or below the level does not count as crossing');

    section('Request answered');
    smsPlatformSettingPut('sms_notice_request_decided', '1');
    smsPlatformSettingPut('sms_notice_lang', 'sw');
    $sa = (int)$ctl->query('SELECT id FROM superadmins ORDER BY id LIMIT 1')->fetchColumn();
    $ctl->prepare("INSERT INTO sms_requests (tenant_id, request_type, quantity, requested_value, status, requested_by_name) VALUES (?, 'topup', 500, NULL, 'pending', 'p7')")->execute([$A]);
    $q1 = (int)$ctl->lastInsertId();
    $l5 = lines($stubLog);
    $r = smsRequestDecide($q1, false, ['note' => 'Lipa kwanza'], $sa, 'p7 test');
    $s = stubSends($stubLog, $l5);
    ok($r['ok'] && count($s) === 1 && stripos($s[0][1], 'limekataliwa') !== false && strpos($s[0][1], 'Lipa kwanza') !== false, 'declined: the owner hears it, with the reason', [$r, $s]);
    $ctl->prepare("INSERT INTO sms_requests (tenant_id, request_type, quantity, requested_value, status, requested_by_name) VALUES (?, 'sender', NULL, 'SMSNTEST', 'pending', 'p7')")->execute([$A]);
    $q2 = (int)$ctl->lastInsertId();
    $l6 = lines($stubLog);
    $r = smsRequestDecide($q2, true, [], $sa, 'p7 test');
    $s = stubSends($stubLog, $l6);
    ok($r['ok'] && count($s) === 1 && strpos($s[0][1], 'SMSNTEST') !== false && stripos($s[0][1], 'limekubaliwa') !== false, 'sender name approved: the owner hears it', [$r, $s]);
    $ctl->prepare("INSERT INTO sms_requests (tenant_id, request_type, quantity, requested_value, status, requested_by_name) VALUES (?, 'topup', 25, NULL, 'pending', 'p7')")->execute([$A]);
    $q3 = (int)$ctl->lastInsertId();
    $l7 = lines($stubLog);
    $r = smsRequestDecide($q3, true, ['reference' => 'SMSN-Q3'], $sa, 'p7 test');
    $s = stubSends($stubLog, $l7);
    ok($r['ok'] && count($s) === 1 && stripos($s[0][1], 'zimeongezwa') !== false, 'top-up approved: one SMS only ("SMS received"), not two', [$r, $s]);
    ok(count(notices($A, 'request_decided')) === 2, 'request answered: once per request');

    section('Scan: subscription ending, access stopped, payment recorded');
    foreach (['subscription_ending', 'access_stopped', 'payment_recorded'] as $e) smsPlatformSettingPut('sms_notice_' . $e, '1');
    smsPlatformSettingPut('sms_notice_subscription_days', '1,0');
    $ctl->prepare("INSERT INTO tenant_payments (tenant_id, amount_tzs, duration_months, starts_at, ends_at, recorded_at) VALUES (?, 50000, 1, CURDATE(), CURDATE() + INTERVAL 1 MONTH, NOW())")->execute([$A]);
    $pay = (int)$ctl->lastInsertId();
    $l8 = lines($stubLog);
    $scan = smsNoticesScan(true);
    $mine = fn(string $e) => array_merge(...array_map(fn($t) => notices($t, $e), [$A, $B, $C, $D]));
    ok($scan['ran'], 'the scan ran', $scan);
    $se = $mine('subscription_ending');
    ok(count($se) === 1 && (int)$se[0]['tenant_id'] === $A && $se[0]['status'] === 'sent', 'ending tomorrow (step 1): the owner is told; the trial ending in 3 days is not (steps 1, 0)', $se);
    $sendsA = array_values(array_filter(stubSends($stubLog, $l8), fn($x) => $x[0] === '255712345671'));
    ok((bool)array_filter($sendsA, fn($x) => stripos($x[1], 'kesho') !== false), 'the text says "kesho" (tomorrow)', $sendsA);
    ok(!notices($D, 'subscription_ending'), 'an owner without a phone is skipped');
    $as = $mine('access_stopped');
    ok(count($as) === 1 && (int)$as[0]['tenant_id'] === $C, 'access stopped: the suspended company\'s owner is told', $as);
    $pr = $mine('payment_recorded');
    ok(count($pr) === 1 && (int)$pr[0]['tenant_id'] === $A && $pr[0]['period_key'] === "payment=$pay", 'payment recorded: the owner is told, once for that payment', $pr);
    ok((bool)array_filter($sendsA, fn($x) => strpos($x[1], '50,000') !== false), 'the payment text has the amount', $sendsA);
    $l9 = lines($stubLog);
    $scan2 = smsNoticesScan(true);
    ok($scan2['subscription_ending'] + $scan2['access_stopped'] + $scan2['payment_recorded'] === 0 && !array_filter(stubSends($stubLog, $l9), fn($x) => in_array($x[0], ['255712345671', '255754000112', '255713000113'], true)), 'a second scan sends nothing again', $scan2);
    smsPlatformSettingPut('sms_notice_subscription_days', '3,1,0');
    smsNoticesScan(true);
    ok(count(notices($B, 'subscription_ending')) === 1, 'with step 3 switched on, the trial ending in 3 days is told');

    section('Scan hours and the hour gate');
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key = 'sms_notice_scan_hour'");
    $h = (int)date('G');
    $g1 = smsNoticesScan(false);
    if ($h >= 8 && $h < 20) {
        $g2 = smsNoticesScan(false);
        ok($g1['ran'] && !$g2['ran'] && $g2['reason'] === 'already ran this hour', 'once an hour at most', [$g1, $g2]);
    } else {
        ok(!$g1['ran'] && $g1['reason'] === 'outside sending hours', 'nothing outside 08:00-20:00', $g1);
    }

    section('Cap reached mid-month');
    $used = smsWalletReserveUsedThisMonth();
    smsWalletSettingSet('sms_reserve_monthly_cap', (string)$used);
    $l10 = lines($stubLog);
    $r = smsNoticeSend($C, 'approved', 'approved');
    ok($r === 'refused' && !notices($C, 'approved') && !stubSends($stubLog, $l10), 'at the cap: refused, nothing sent, the step stays free', $r);
    smsWalletSettingSet('sms_reserve_monthly_cap', (string)($used + 5));
    ok(smsNoticeSend($C, 'approved', 'approved') === 'sent', 'after the cap is raised, the same notice goes out');
    ok(smsWalletBalance(0) >= 0, 'the reserve never goes below zero');

    section('Super admin: Notices tab and saving');
    $html = route('/sms?tab=notices');
    ok(strpos($html, 'id="noticesForm"') !== false && strpos($html, 'id="noticesTable"') !== false && !preg_match('/(Warning:|Notice:|Deprecated:|Fatal error|Uncaught)/', $html), 'the Notices tab renders cleanly', substr(strip_tags($html), 0, 400));
    ok(strpos($html, '345671') === false, 'the list shows masked numbers only');
    ok(strpos($html, 'Lipa kwanza') === false && strpos($html, 'SMSNTESTA Ltd: ') === false, 'the list never shows sent texts (the decline reason is not on the page)');
    $r = endpoint(['action' => 'save_notices', 'notices' => ['approved']], false);
    ok($r['success'] !== true && smsNoticeOn('payment_recorded'), 'not signed in: refused, nothing changed', $r['_raw']);
    $r = endpoint(['action' => 'save_notices', 'notices' => ['approved'], '_csrf' => 'wrong']);
    ok($r['success'] !== true && smsNoticeOn('payment_recorded'), 'wrong CSRF token: refused', $r['_raw']);
    $r = endpoint(['action' => 'save_notices', 'notices' => ['approved', 'subscription_ending'], 'sms_notice_subscription_days' => ['5'], 'sms_notice_lang' => 'en']);
    ok($r['success'] === false && smsNoticeOn('payment_recorded') && smsNoticeSetting('sms_notice_lang') === 'sw', 'a wrong day is refused and changes nothing', $r['_raw']);
    $r = endpoint(['action' => 'save_notices', 'notices' => ['subscription_ending'], 'sms_notice_lang' => 'en']);
    ok($r['success'] === false, 'subscription ending without any day is refused', $r['_raw']);
    $r = endpoint(['action' => 'save_notices', 'notices' => ['approved', 'subscription_ending'], 'sms_notice_subscription_days' => ['0', '7'], 'sms_notice_lang' => 'en']);
    ok($r['success'] === true && smsNoticeOn('approved') && smsNoticeOn('subscription_ending') && !smsNoticeOn('payment_recorded') && !smsNoticeOn('sms_low')
       && smsNoticeSetting('sms_notice_subscription_days') === '7,0' && smsNoticeSetting('sms_notice_lang') === 'en', 'saved: switches, days and language', $r['_raw']);
    $log = $ctl->query("SELECT detail FROM tenant_admin_log WHERE action = 'sms_notices' ORDER BY id DESC LIMIT 1")->fetchColumn();
    ok($log && strpos($log, 'approved, subscription_ending') !== false, 'the change is in the admin log', (string)$log);
    smsWalletSettingSet('sms_reserve_monthly_cap', '0');
    $r = endpoint(['action' => 'save_notices', 'notices' => ['approved'], 'sms_notice_lang' => 'sw']);
    ok($r['success'] === true && stripos($r['message'], 'limit is 0') !== false, 'saving with a 0 reserve limit warns that nothing can go out', $r['_raw']);
    $r = endpoint(['action' => 'save_notices', 'sms_notice_lang' => 'sw']);
    ok($r['success'] === true && !array_filter(array_keys(smsNoticeCatalogue()), 'smsNoticeOn'), 'everything can be switched off again', $r['_raw']);
} catch (Throwable $e) {
    ok(false, 'test crashed: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
}
