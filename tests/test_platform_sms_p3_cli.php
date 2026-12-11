<?php
/**
 * tests/test_platform_sms_p3_cli.php — platform SMS phase 3 (sms_plan.md): Platform Administration → SMS.
 * The page (all five tabs), actions/superadmin_sms.php (guards, switch, settings, give, reverse, history,
 * requests approve/decline, platform settings, NextSMS top-up, balance refresh), route, menu and bell links.
 *
 * Talks only to tests/_nextsms_stub.php on 127.0.0.1; alerts are captured, never e-mailed.
 * Leaves nothing behind in the control database.
 *   php tests/test_platform_sms_p3_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

if (($argv[1] ?? '') === '--endpoint') {
    $file = (string)$argv[2];
    $post = json_decode((string)base64_decode((string)$argv[3]), true) ?: [];
    $_SERVER['REQUEST_METHOD'] = (string)($argv[4] ?? 'POST');
    $_SERVER['HTTP_HOST']      = (string)($argv[5] ?? 'localhost');
    $_SERVER['REQUEST_URI']    = '/' . $file;
    if ((string)($argv[6] ?? '0') === '1') {
        require_once __DIR__ . '/../core/superadmin_auth.php';
        require_once __DIR__ . '/../helpers.php';
        superadminSessionReady();
        require_once __DIR__ . '/../core/control_db.php';
        $row = getControlPdo()->query('SELECT id FROM superadmins ORDER BY id LIMIT 1')->fetch();
        if ($row) $_SESSION['superadmin_id'] = (int)$row['id'];
        if (!array_key_exists('_csrf', $post)) $post['_csrf'] = csrf_token();
    }
    $_POST = $post;
    require __DIR__ . '/../' . $file;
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
require_once ROOT_DIR . '/core/superadmin_auth.php';

$pass = 0; $fail = 0;
function ok($c, $m, $d = '') { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m" . ($d !== '' ? "\n      -> " . substr($d, 0, 600) : '') . "\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }

$ctl = getControlPdo();
$BASE = getenv('TENANT_BASE_DOMAIN') ?: 'dev.bms.local';
define('SA_HOST', superadminHostLabel() . '.' . $BASE);
$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/bms_sms_p3_' . getmypid();
@mkdir($tmp);
$cfgFile = "$tmp/sms.php"; $stubLog = "$tmp/stub.log"; $capture = "$tmp/alerts.log";
$port = 18990 + (getmypid() % 9);
file_put_contents($cfgFile, "<?php return ['token' => 'good-token-p3', 'mode' => 'test'];");
$env = getenv(); $env = is_array($env) ? $env : [];
$env['NEXTSMS_STUB_LOG'] = $stubLog;
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", ROOT_DIR . '/tests/_nextsms_stub.php'],
                  [1 => ['file', "$tmp/stub.out", 'a'], 2 => ['file', "$tmp/stub.err", 'a']], $pipes, ROOT_DIR, $env);
for ($i = 0; $i < 200; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }   // up to 20 s
putenv("BMS_SMS_CONFIG=$cfgFile"); putenv("BMS_NEXTSMS_BASE=http://127.0.0.1:$port"); putenv("BMS_SMS_ALERT_CAPTURE_FILE=$capture");
smsPlatformAccount(true);

$T = (int)$ctl->query("SELECT id FROM tenants WHERE status IN ('active','trial') ORDER BY id LIMIT 1")->fetchColumn();
$T2 = (int)$ctl->query("SELECT id FROM tenants WHERE status IN ('active','trial') AND id <> $T ORDER BY id LIMIT 1")->fetchColumn();
$DEL = (int)$ctl->query("SELECT id FROM tenants WHERE status = 'deleted' ORDER BY id LIMIT 1")->fetchColumn();
$snap = [];
foreach ([$T, $T2] as $x) $snap[$x] = $ctl->query("SELECT * FROM sms_accounts WHERE tenant_id = $x")->fetch(PDO::FETCH_ASSOC) ?: null;
$snapPS = $ctl->query("SELECT setting_key, setting_value FROM platform_settings WHERE setting_key LIKE 'sms%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$reserveExisted = (bool)$ctl->query('SELECT 1 FROM sms_accounts WHERE tenant_id = 0')->fetchColumn();
$max = [];
foreach (['sms_ledger', 'sms_requests', 'sms_messages', 'superadmin_notifications', 'tenant_admin_log'] as $tb) $max[$tb] = (int)$ctl->query("SELECT COALESCE(MAX(id),0) FROM $tb")->fetchColumn();

function endpoint(array $post, array $o = []): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --endpoint ' . escapeshellarg('actions/superadmin_sms.php') . ' '
         . escapeshellarg(base64_encode(json_encode($post))) . ' ' . escapeshellarg($o['method'] ?? 'POST') . ' '
         . escapeshellarg($o['host'] ?? SA_HOST) . ' ' . escapeshellarg(array_key_exists('auth', $o) && !$o['auth'] ? '0' : '1');
    $out = []; exec($cmd . ' 2>&1', $out);
    $raw = implode("\n", $out);
    $j = json_decode($raw, true);
    return is_array($j) ? $j + ['_raw' => $raw] : ['success' => null, 'message' => '', '_raw' => $raw];
}
function route(string $uri): string {
    $out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --route ' . escapeshellarg(SA_HOST) . ' ' . escapeshellarg($uri) . ' 2>&1', $out);
    return implode("\n", $out);
}
function clean(string $html): bool { return !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error|Uncaught)\b/', $html); }
function acct(int $t): array { return smsWalletAccount($t); }

try {
    if (!$T || !$T2) { ok(false, 'needs two local companies'); throw new RuntimeException('no tenants'); }
    $ctl->exec("DELETE FROM sms_accounts WHERE tenant_id IN ($T, $T2)");
    foreach (['sms_cost_per_part' => '11', 'sms_min_margin' => '2', 'sms_default_price' => '15'] as $k => $v) smsWalletSettingSet($k, $v);
    require_once __DIR__ . '/_sms_alloc_helper.php'; smsTestAllocate(3000);
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key = 'sms_provider_balance'");

    section('Wiring');
    ok(isset(superadminRouteMap()['sms']) && basename(superadminRouteMap()['sms']) === 'sms.php', 'route /sms → app/superadmin/sms.php');
    ok(superadminShortUrlFor('app/superadmin/sms.php') === '/sms', 'the long address redirects to /sms');
    $ui = file_get_contents(ROOT_DIR . '/core/superadmin_ui.php');
    ok(strpos($ui, "\$navItem('sms'") !== false, 'SMS is in the super admin menu');
    ok(strpos($ui, "'sms_alert'") !== false && strpos($ui, "'sms_request'") !== false, 'bell: SMS alerts and requests open the SMS page');

    section('Guards');
    $r = endpoint(['action' => 'set_enabled', 'tenant_id' => $T, 'enabled' => '1'], ['method' => 'GET']);
    ok($r['success'] === false && stripos($r['message'], 'not allowed') !== false, 'GET is refused (405)', $r['_raw']);
    $r = endpoint(['action' => 'set_enabled', 'tenant_id' => $T, 'enabled' => '1'], ['auth' => false]);
    ok($r['success'] !== true && (int)acct($T)['enabled'] === 0, 'not signed in: refused, nothing changed', $r['_raw']);
    $r = endpoint(['action' => 'set_enabled', 'tenant_id' => $T, 'enabled' => '1', '_csrf' => 'wrong']);
    ok($r['success'] !== true && (int)acct($T)['enabled'] === 0, 'wrong CSRF token: refused', $r['_raw']);
    $sub = (string)$ctl->query("SELECT subdomain FROM tenants WHERE id = $T")->fetchColumn();
    $r = endpoint(['action' => 'set_enabled', 'tenant_id' => $T, 'enabled' => '1'], ['host' => "$sub.$BASE"]);
    ok($r['success'] !== true && (int)acct($T)['enabled'] === 0, "from a company's own address: refused", $r['_raw']);
    ok(endpoint(['action' => 'nope'])['success'] === false, 'unknown action refused');
    if ($DEL) ok(endpoint(['action' => 'set_enabled', 'tenant_id' => $DEL, 'enabled' => '1'])['success'] === false, 'a deleted company is refused');
    ok(endpoint(['action' => 'set_enabled', 'tenant_id' => '0', 'enabled' => '1'])['success'] === false, 'the reserve cannot be "switched on" as a company');

    section('Switch and company settings');
    $r = endpoint(['action' => 'set_enabled', 'tenant_id' => $T, 'enabled' => '1']);
    ok($r['success'] === true && (int)acct($T)['enabled'] === 1, 'switched on', $r['_raw']);
    ok((bool)$ctl->query("SELECT 1 FROM tenant_admin_log WHERE id > {$max['tenant_admin_log']} AND action = 'sms_enabled' AND tenant_id = $T")->fetchColumn(), 'written to the audit log');
    ok(endpoint(['action' => 'update_account', 'tenant_id' => $T, 'sender_name' => '9BAD', 'price' => '15', 'low_threshold' => '50'])['success'] === false, 'a bad sender name is refused');
    ok(endpoint(['action' => 'update_account', 'tenant_id' => $T, 'sender_name' => '', 'price' => '12', 'low_threshold' => '50'])['success'] === false && (float)acct($T)['price'] === 15.0, 'a price below cost + margin is refused');
    ok(endpoint(['action' => 'update_account', 'tenant_id' => $T, 'sender_name' => '', 'price' => '15', 'low_threshold' => 'x'])['success'] === false, 'a bad low level is refused');
    $r = endpoint(['action' => 'update_account', 'tenant_id' => $T, 'sender_name' => 'DUKA BORA', 'price' => '18', 'low_threshold' => '40', 'essential_fallback' => '1']);
    $a = acct($T);
    ok($r['success'] === true && $a['sender_name'] === 'DUKA BORA' && (float)$a['price'] === 18.0 && (int)$a['low_threshold'] === 40 && (int)$a['essential_fallback'] === 1, 'sender, price, low level and fallback saved', $r['_raw']);
    $r = endpoint(['action' => 'update_account', 'tenant_id' => $T, 'sender_name' => '', 'price' => '18', 'low_threshold' => '40']);
    ok($r['success'] === true && acct($T)['sender_name'] === null && (int)acct($T)['essential_fallback'] === 0, 'clearing the name and unticking the fallback saves both');

    section('Give, history, reverse');
    $ref = 'P3-INV-' . getmypid();
    ok(endpoint(['action' => 'give', 'tenant_id' => $T, 'parts' => '100', 'reference' => ''])['success'] === false, 'a give without a reference is refused');
    ok(endpoint(['action' => 'give', 'tenant_id' => $T, 'parts' => '1.5', 'reference' => $ref])['success'] === false, 'a fraction is refused');
    $r = endpoint(['action' => 'give', 'tenant_id' => $T, 'parts' => '100', 'reference' => $ref, 'note' => 'paid']);
    ok($r['success'] === true && smsWalletBalance($T) === 100 && (int)$r['balance'] === 100, 'gave 100 SMS (balance read from NextSMS through the stub)', $r['_raw']);
    $line = $ctl->query("SELECT * FROM sms_ledger WHERE tenant_id = $T AND reference = " . $ctl->quote($ref))->fetch(PDO::FETCH_ASSOC);
    ok($line && (float)$line['amount'] === 1800.0 && strpos((string)$line['created_by'], 'superadmin:') === 0, 'at the company price (100 × 18) and who gave it');
    ok(endpoint(['action' => 'give', 'tenant_id' => $T, 'parts' => '100', 'reference' => $ref])['success'] === false && smsWalletBalance($T) === 100, 'the same reference cannot give twice');
    $r = endpoint(['action' => 'give', 'tenant_id' => $T, 'parts' => '5', 'free' => '1', 'note' => 'welcome']);
    ok($r['success'] === true && smsWalletBalance($T) === 105, 'a free gift with a note');
    $r = endpoint(['action' => 'ledger', 'tenant_id' => $T]);
    ok($r['success'] === true && (int)$r['balance'] === 105 && count($r['lines']) === 2 && $r['lines'][0]['can_reverse'] === true, 'history lists both credits, newest first, reversible', $r['_raw']);
    $freeId = (int)$r['lines'][0]['id'];
    ok(endpoint(['action' => 'reverse', 'ledger_id' => $freeId, 'reason' => ''])['success'] === false, 'a reversal without a reason is refused');
    $r = endpoint(['action' => 'reverse', 'ledger_id' => $freeId, 'reason' => 'mistake']);
    ok($r['success'] === true && smsWalletBalance($T) === 100, 'reversed', $r['_raw']);
    $r = endpoint(['action' => 'ledger', 'tenant_id' => $T]);
    $rev = array_values(array_filter($r['lines'], fn($l) => $l['id'] === $freeId))[0] ?? [];
    ok(($rev['reversed'] ?? false) === true && ($rev['can_reverse'] ?? true) === false, 'the history shows it as reversed');
    ok(endpoint(['action' => 'reverse', 'ledger_id' => $freeId, 'reason' => 'again'])['success'] === false, 'a credit is reversed only once');
    $r = endpoint(['action' => 'give', 'tenant_id' => '0', 'parts' => '30', 'reference' => 'P3-RESERVE-' . getmypid()]);
    ok($r['success'] === true && smsWalletBalance(0) >= 30, 'the reserve is funded (at cost)', $r['_raw']);
    file_put_contents("$stubLog.balance", '100');     // NextSMS holds TSh 100 = 9 SMS at cost
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key = 'sms_provider_balance'");
    $r = endpoint(['action' => 'give', 'tenant_id' => $T, 'parts' => '50', 'reference' => 'P3-OVER-' . getmypid()]);
    ok($r['success'] === false && stripos($r['message'], 'topped up') !== false, 'NextSMS holding less than BMS has: refused, saying why', $r['_raw']);
    unlink("$stubLog.balance");
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key = 'sms_provider_balance'");

    section('Requests');
    $q = smsRequestCreate($T2, 'topup', 200, null, 'for the holiday sale', 7, 'Owner Test');
    ok($q['ok'] && $q['id'] > 0, 'a company asks for 200 SMS');
    ok((bool)$ctl->query("SELECT 1 FROM superadmin_notifications WHERE id > {$max['superadmin_notifications']} AND type = 'sms_request' AND tenant_id = $T2")->fetchColumn(), 'the bell rings');
    $mail = is_file($capture) ? (string)file_get_contents($capture) : '';
    ok(strpos($mail, 'SMS request: 200 SMS') !== false && strpos($mail, 'Requests') !== false, 'and the superadmins get an e-mail (captured, not sent)', substr($mail, -300));
    ok(!smsRequestCreate($T2, 'topup', 50, null, '', 7, 'Owner Test')['ok'], 'only one waiting request of a kind');
    ok(!smsRequestCreate($T2, 'topup', 0, null, '', 7, null)['ok'] && !smsRequestCreate($T2, 'sender', null, 'X', '', 7, null)['ok'], 'bad quantity / bad name refused');
    $r = endpoint(['action' => 'decide_request', 'request_id' => $q['id'], 'decision' => 'approve', 'parts' => '200', 'reference' => '']);
    $st = $ctl->query("SELECT status FROM sms_requests WHERE id = {$q['id']}")->fetchColumn();
    ok($r['success'] === false && $st === 'pending', 'approve without a payment reference: refused, still waiting', $r['_raw']);
    file_put_contents("$stubLog.balance", '100');
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key = 'sms_provider_balance'");
    $r = endpoint(['action' => 'decide_request', 'request_id' => $q['id'], 'decision' => 'approve', 'parts' => '200', 'reference' => 'P3-REQ-' . getmypid()]);
    $st = $ctl->query("SELECT status, ledger_id FROM sms_requests WHERE id = {$q['id']}")->fetch(PDO::FETCH_ASSOC);
    ok($r['success'] === false && $st['status'] === 'pending' && $st['ledger_id'] === null && smsWalletBalance($T2) === 0, 'the give is refused (no stock): the request goes back to waiting, nothing given', $r['_raw']);
    unlink("$stubLog.balance");
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key = 'sms_provider_balance'");
    // Two super admins approve at the same moment: exactly one gives.
    $cmds = [];
    foreach ([1, 2] as $n) {
        $post = ['action' => 'decide_request', 'request_id' => $q['id'], 'decision' => 'approve', 'parts' => '150', 'reference' => "P3-REQ-$n-" . getmypid(), 'note' => 'paid'];
        $cmds[] = proc_open([PHP_BINARY, __FILE__, '--endpoint', 'actions/superadmin_sms.php', base64_encode(json_encode($post)), 'POST', SA_HOST, '1'],
                            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp[$n], ROOT_DIR);
    }
    $outs = [];
    foreach ($cmds as $i => $p) { $outs[] = stream_get_contents($pp[$i + 1][1]); proc_close($p); }
    $wins = count(array_filter($outs, fn($o) => strpos($o, '"success":true') !== false));
    $st = $ctl->query("SELECT status, ledger_id, decision_note FROM sms_requests WHERE id = {$q['id']}")->fetch(PDO::FETCH_ASSOC);
    ok($wins === 1 && smsWalletBalance($T2) === 150, 'two approvals at once: exactly one gives (150, not 300)', implode(' | ', $outs));
    ok($st['status'] === 'approved' && (int)$st['ledger_id'] > 0 && $st['decision_note'] === 'paid', 'the request is approved and points at its ledger line');
    ok(endpoint(['action' => 'decide_request', 'request_id' => $q['id'], 'decision' => 'decline', 'note' => 'x'])['success'] === false, 'an answered request cannot be answered again');
    $s = smsRequestCreate($T2, 'sender', null, 'MAMA ROSE', '', 7, 'Owner Test');
    $r = endpoint(['action' => 'decide_request', 'request_id' => $s['id'], 'decision' => 'approve']);
    ok($s['ok'] && $r['success'] === true && acct($T2)['sender_name'] === 'MAMA ROSE', 'approving a sender name sets it on the company', $r['_raw']);
    ok(strpos((string)@file_get_contents($capture), 'Sender name request: MAMA ROSE') !== false, 'a sender name request is e-mailed too');
    smsWalletUpdateAccount($T2, ['sender_name' => '']);
    $s2 = smsRequestCreate($T2, 'sender', null, 'MAMA ROSE', '', 7, 'Owner Test');
    ok(endpoint(['action' => 'decide_request', 'request_id' => $s2['id'], 'decision' => 'approve', 'sender_name' => 'M@MA'])['success'] === false
       && $ctl->query("SELECT status FROM sms_requests WHERE id = {$s2['id']}")->fetchColumn() === 'pending', 'a corrected name that is not valid is refused; the request still waits');
    $r = endpoint(['action' => 'decide_request', 'request_id' => $s2['id'], 'decision' => 'approve', 'sender_name' => 'MAMAROSE']);
    $row = $ctl->query("SELECT status, requested_value, decision_note FROM sms_requests WHERE id = {$s2['id']}")->fetch(PDO::FETCH_ASSOC);
    ok($r['success'] === true && acct($T2)['sender_name'] === 'MAMAROSE' && $row['requested_value'] === 'MAMA ROSE' && strpos((string)$row['decision_note'], 'MAMAROSE') !== false,
       'approved under the exact NextSMS spelling: the company sends as MAMAROSE, the note says so, the request keeps what was asked', [$r['_raw'], $row]);
    smsWalletUpdateAccount($T2, ['sender_name' => 'MAMA ROSE']);
    $d = smsRequestCreate($T2, 'topup', 10, null, '', 7, 'Owner Test');
    ok(endpoint(['action' => 'decide_request', 'request_id' => $d['id'], 'decision' => 'decline', 'note' => ''])['success'] === false, 'declining needs a reason');
    $r = endpoint(['action' => 'decide_request', 'request_id' => $d['id'], 'decision' => 'decline', 'note' => 'please pay invoice first']);
    $st = $ctl->query("SELECT status, decision_note, decided_by FROM sms_requests WHERE id = {$d['id']}")->fetch(PDO::FETCH_ASSOC);
    ok($r['success'] === true && $st['status'] === 'declined' && $st['decision_note'] === 'please pay invoice first' && $st['decided_by'] !== null, 'declined with the reason and who', $r['_raw']);
    $c = smsRequestCreate($T2, 'topup', 10, null, '', 7, 'Owner Test');
    ok(!smsRequestCancel($T, $c['id'])['ok'] && smsRequestCancel($T2, $c['id'])['ok'] && !smsRequestCancel($T2, $c['id'])['ok'], 'a company withdraws only its own waiting request, once');

    section('Platform settings, NextSMS top-up, balance');
    ok(endpoint(['action' => 'save_settings', 'sms_cost_per_part' => '11', 'sms_min_margin' => '2', 'sms_default_price' => '12'])['success'] === false, 'a default price below cost + margin is refused');
    ok(endpoint(['action' => 'save_settings', 'sms_company_daily_ceiling' => '0'])['success'] === false && endpoint(['action' => 'save_settings', 'sms_reserve_monthly_cap' => '-1'])['success'] === false
       && endpoint(['action' => 'save_settings', 'sms_cost_per_part' => 'abc'])['success'] === false, 'out-of-range or non-numbers refused');
    $before = smsWalletSetting('sms_company_daily_ceiling');
    ok(endpoint(['action' => 'save_settings', 'sms_company_daily_ceiling' => '500', 'sms_default_price' => '1'])['success'] === false && smsWalletSetting('sms_company_daily_ceiling') === $before, 'one bad value saves nothing');
    $r = endpoint(['action' => 'save_settings', 'sms_cost_per_part' => '11', 'sms_min_margin' => '8', 'sms_default_price' => '20', 'sms_company_daily_ceiling' => '1500', 'sms_reserve_monthly_cap' => '300', 'sms_essential_fallback_cap' => '5', 'sms_reconcile_tolerance' => '50']);
    ok($r['success'] === true && smsWalletSetting('sms_default_price') === '20' && smsWalletSetting('sms_reconcile_tolerance') === '50' && smsWalletSetting('sms_company_daily_ceiling') === '1500', 'valid settings saved', $r['_raw']);
    ok(stripos($r['message'], 'below the minimum') !== false, 'it warns that company prices are now below the new minimum (T2 at 15 < 19)');
    smsWalletSettingSet('sms_min_margin', '2'); smsWalletSettingSet('sms_reconcile_tolerance', '0');
    ok(endpoint(['action' => 'provider_topup', 'amount' => '0', 'reference' => 'X'])['success'] === false && endpoint(['action' => 'provider_topup', 'amount' => '5000', 'reference' => ''])['success'] === false, 'a NextSMS top-up needs an amount and a receipt');
    ok(endpoint(['action' => 'provider_topup', 'amount' => '55000', 'reference' => 'NS-RCPT-' . getmypid()])['success'] === true, 'a NextSMS top-up is recorded');
    $r = endpoint(['action' => 'refresh_balance']);
    ok($r['success'] === true && (float)$r['balance'] === 66036.0, 'refresh reads the live NextSMS balance', $r['_raw']);
    ok(strpos(json_encode($r), 'good-token-p3') === false, 'the token never appears in an answer');
    ok(stripos($r['message'], 'BMS has') !== false && stripos($r['message'], 'Not allocated to BMS') !== false && isset($r['stock']['bms_remaining']), 'refresh says what BMS and NextSMS each have left', $r['_raw']);

    section('Allocate to BMS / return to NextSMS');
    $allocMax = (int)$ctl->query('SELECT COALESCE(MAX(id), 0) FROM sms_allocations')->fetchColumn();
    ok(endpoint(['action' => 'allocate', 'type' => 'allocate', 'parts' => '1.5'])['success'] === false, 'whole SMS only');
    ok(endpoint(['action' => 'allocate', 'type' => 'allocate', 'parts' => '99999999'])['success'] === false, 'more than NextSMS holds refused');
    $before = smsWalletFreeStock(66036.0)['free'];
    $r = endpoint(['action' => 'allocate', 'type' => 'allocate', 'parts' => '50', 'reference' => 'P3-ALLOC-' . getmypid()]);
    ok($r['success'] === true && smsWalletFreeStock(66036.0)['free'] === $before + 50, 'allocate 50 (NextSMS read live)', $r['_raw']);
    ok(endpoint(['action' => 'allocate', 'type' => 'return', 'parts' => '20'])['success'] === false, 'a return needs a note');
    $r = endpoint(['action' => 'allocate', 'type' => 'return', 'parts' => '20', 'note' => 'p3 test']);
    ok($r['success'] === true && smsWalletFreeStock(66036.0)['free'] === $before + 30, 'return 20', $r['_raw']);
    ok((bool)$ctl->query("SELECT 1 FROM tenant_admin_log WHERE action = 'sms_allocation' AND created_at >= NOW() - INTERVAL 5 MINUTE LIMIT 1")->fetchColumn(), 'both are in the super admin action log');

    section('The page');
    // A message row so the Messages tab has something to show.
    $ctl->prepare("INSERT INTO sms_messages (reference, tenant_id, outbox_id, paid_by, kind, event, recipient_masked, sender, mode, parts_held, parts, price, status)
                   VALUES (?, ?, 999001, ?, 'manual', 'manual', '2557******78', 'BJP TECH', 'test', 1, 1, 15, 'sent')")->execute(['BMS.P3.' . $T2 . '.999001', $T2, $T2]);
    foreach (['overview', 'companies', 'requests', 'messages', 'settings'] as $tab) {
        $html = route('/sms?tab=' . $tab . ($tab === 'requests' ? '&status=all' : ''));
        ok(clean($html) && strpos($html, '</html>') !== false && strpos($html, 'superadmin_sms.php') !== false && strpos($html, 'SA_CSRF_TOKEN') !== false, "tab $tab renders cleanly", substr($html, 0, 600));
        ok(strpos($html, 'good-token-p3') === false, "tab $tab never shows the token");
        if ($tab === 'overview') ok(strpos($html, smsPlatformTokenFingerprint()) !== false && strpos($html, '66,036.00') !== false && strpos($html, 'js-alloc') !== false && strpos($html, 'allocModal') !== false, 'overview: token fingerprint, NextSMS balance, allocate / return');
        if ($tab === 'companies') ok(strpos($html, 'DUKA BORA') === false && strpos($html, 'MAMA ROSE') !== false && strpos($html, 'js-give') !== false && strpos($html, 'bi-gear-fill') !== false, 'companies: sender names, gear menu with Give');
        if ($tab === 'requests') ok(strpos($html, 'please pay invoice first') !== false && strpos($html, 'MAMA ROSE') !== false, 'requests: history with decisions');
        if ($tab === 'messages') ok(strpos($html, '2557******78') !== false && !preg_match('/2557\d{8}/', $html), 'messages: masked numbers only');
        if ($tab === 'settings') ok(strpos($html, 'name="sms_reserve_monthly_cap"') !== false && strpos($html, 'name="sms_reconcile_tolerance"') !== false && strpos($html, 'sms_other_systems_share') === false, 'settings: every limit is editable; no share kept for other systems');
    }
    $html = route('/sms?tab=companies&q=' . rawurlencode('zzzz-no-such-company'));
    ok(clean($html) && strpos($html, 'companiesTable') !== false, 'an empty company search renders cleanly');
    $html = route('/sms?tab=messages&tenant_id=999999999&from=2001-01-01&to=2001-01-02');
    ok(clean($html) && strpos($html, 'messagesTable') !== false, 'an empty messages filter renders cleanly');
    $html = route('/sms?tab=<script>');
    ok(clean($html) && strpos($html, '<script>"') === false, 'a strange tab falls back to Overview');
} catch (Throwable $e) {
    ok(false, 'unexpected error: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if (isset($allocMax)) $ctl->exec("DELETE FROM sms_allocations WHERE id > $allocMax");
    foreach ([$T, $T2] as $x) {
        if (!$x) continue;
        $ctl->exec("DELETE FROM sms_ledger WHERE tenant_id = $x AND id > {$max['sms_ledger']}");
        $ctl->exec("DELETE FROM sms_messages WHERE tenant_id = $x AND id > {$max['sms_messages']}");
        $ctl->exec("DELETE FROM sms_accounts WHERE tenant_id = $x");
        if ($snap[$x] ?? null) {
            $cols = array_keys($snap[$x]);
            $ctl->prepare('INSERT INTO sms_accounts (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($snap[$x]));
        }
    }
    $ctl->exec("DELETE FROM sms_ledger WHERE tenant_id = 0 AND id > {$max['sms_ledger']}");
    if (!$reserveExisted) $ctl->exec('DELETE FROM sms_accounts WHERE tenant_id = 0');
    $ctl->exec("DELETE FROM sms_requests WHERE id > {$max['sms_requests']}");
    $ctl->exec("DELETE FROM superadmin_notifications WHERE id > {$max['superadmin_notifications']} AND type IN ('sms_alert','sms_request')");
    $ctl->exec("DELETE FROM tenant_admin_log WHERE id > {$max['tenant_admin_log']} AND action LIKE 'sms\\_%'");
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key LIKE 'sms%'");
    foreach ($snapPS as $k => $v) $ctl->prepare('INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$k, $v]);
    if (is_resource($stub)) { proc_terminate($stub); proc_close($stub); }
    foreach (glob("$tmp/*") ?: [] as $f) @unlink($f);
    foreach (['.state', '.lost', '.down', '.balance'] as $s) @unlink($stubLog . $s);
    @rmdir($tmp);
}

echo "\n" . ($fail === 0 ? "ALL $pass PASSED" : "$fail FAILED, $pass passed") . "\n";
exit($fail === 0 ? 0 : 1);
