<?php
/**
 * tests/test_platform_sms_p8_cli.php — platform SMS phase 8: delivery reports, settling unclear sends, the company
 * log catching up, daily reconciliation and the stock check. core/sms_delivery.php, cron/sms_status.php,
 * cron/sms_worker.php (sync), the super admin overview and the company Messages tab.
 *
 * NextSMS is tests/_nextsms_stub.php with its state files (.lost, .down, .balance). A throwaway company 'smsdtest'
 * in the control database; its outbox rows live in this install's own database, marked 'SMSD-TEST'. Alerts are
 * captured, never e-mailed. Leaves nothing behind.
 *   php tests/test_platform_sms_p8_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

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

$_SERVER['HTTP_HOST'] = 'localhost';
require_once __DIR__ . '/../roots.php';
require_once ROOT_DIR . '/core/sms_delivery.php';
require_once ROOT_DIR . '/core/sms_schema.php';
require_once ROOT_DIR . '/core/sms_outbox.php';
require_once ROOT_DIR . '/core/superadmin_auth.php';
global $pdo;

$pass = 0; $fail = 0;
function ok($c, $m, $d = '') { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m" . ($d !== '' ? "\n      -> " . substr(is_string($d) ? $d : json_encode($d), 0, 600) : '') . "\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }

$ctl = getControlPdo();
$BASE = getenv('TENANT_BASE_DOMAIN') ?: 'dev.bms.local';
define('SA_HOST', superadminHostLabel() . '.' . $BASE);
$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/bms_sms_p8_' . getmypid();
@mkdir($tmp);
$cfgFile = "$tmp/sms.php"; $stubLog = "$tmp/stub.log"; $capture = "$tmp/alerts.log";
$port = 18940 + (getmypid() % 9);
file_put_contents($cfgFile, "<?php return ['token' => 'good-token-p8', 'mode' => 'test'];");
$env = getenv(); $env = is_array($env) ? $env : [];
$env['NEXTSMS_STUB_LOG'] = $stubLog;
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", ROOT_DIR . '/tests/_nextsms_stub.php'],
                  [1 => ['file', "$tmp/stub.out", 'a'], 2 => ['file', "$tmp/stub.err", 'a']], $pipes, ROOT_DIR, $env);
for ($i = 0; $i < 200; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }
putenv("BMS_SMS_CONFIG=$cfgFile"); putenv("BMS_NEXTSMS_BASE=http://127.0.0.1:$port"); putenv("BMS_SMS_ALERT_CAPTURE_FILE=$capture");
smsPlatformAccount(true);
smsEnsureTenantSchema($pdo);

$snapPS = $ctl->query("SELECT setting_key, setting_value FROM platform_settings WHERE setting_key LIKE 'sms%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$reserveRow = $ctl->query('SELECT * FROM sms_accounts WHERE tenant_id = 0')->fetch(PDO::FETCH_ASSOC) ?: null;
$recDays = $ctl->query('SELECT day FROM sms_reconciliations')->fetchAll(PDO::FETCH_COLUMN);
$max = [];
foreach (['sms_ledger', 'sms_messages', 'superadmin_notifications', 'tenant_admin_log', 'sms_reconciliations'] as $tb) {
    $max[$tb] = (int)$ctl->query("SELECT COALESCE(MAX(id),0) FROM $tb")->fetchColumn();
}

register_shutdown_function(function () use ($ctl, $pdo, $snapPS, $reserveRow, $max, $stub, $tmp) {
    global $pass, $fail;
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { $fail++; echo "  \u{2717} crashed: {$err['message']} ({$err['file']}:{$err['line']})\n"; }
    try {
        $pdo->exec("DELETE FROM sms_outbox WHERE body LIKE 'SMSD-TEST%'");
        $ids = $ctl->query("SELECT id FROM tenants WHERE subdomain LIKE 'smsdtest%'")->fetchAll(PDO::FETCH_COLUMN);
        $in = $ids ? implode(',', array_map('intval', $ids)) : '0';
        foreach (['sms_messages', 'sms_ledger', 'superadmin_notifications', 'tenant_admin_log', 'sms_reconciliations'] as $tb) $ctl->exec("DELETE FROM $tb WHERE id > {$max[$tb]}");
        foreach (['sms_messages', 'sms_ledger'] as $tb) $ctl->exec("DELETE FROM $tb WHERE tenant_id IN ($in)");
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

function route(string $uri): string {
    $out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --route ' . escapeshellarg(SA_HOST) . ' ' . escapeshellarg($uri) . ' 2>&1', $out);
    return implode("\n", $out);
}
function msg(int $tid, int $oid): array {
    $st = getControlPdo()->prepare('SELECT * FROM sms_messages WHERE tenant_id = ? AND outbox_id = ?');
    $st->execute([$tid, $oid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
}
function outboxRow(int $id): array {
    global $pdo;
    $st = $pdo->prepare('SELECT * FROM sms_outbox WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
}
function newOutbox(string $to): int {
    global $pdo;
    $pdo->prepare("INSERT INTO sms_outbox (recipient, body, status, context_type, attempts, max_attempts, created_at) VALUES (?, ?, 'sending', 'manual', 0, 3, NOW())")
        ->execute([$to, 'SMSD-TEST message to ' . $to]);
    return (int)$pdo->lastInsertId();
}
function alerts(string $f): string { return is_file($f) ? (string)file_get_contents($f) : ''; }

try {
    foreach (['sms_cost_per_part' => '11', 'sms_min_margin' => '2', 'sms_default_price' => '15', 'sms_reconcile_tolerance' => '0'] as $k => $v) smsWalletSettingSet($k, $v);
    require_once __DIR__ . '/_sms_alloc_helper.php'; smsTestAllocate(500);
    foreach (['sms_provider_balance', 'sms_reconcile_day', 'sms_reconcile_snapshot', 'sms_stock_check_day', 'sms_free_stock_alert'] as $k) $ctl->exec("DELETE FROM platform_settings WHERE setting_key = " . $ctl->quote($k));
    $ctl->exec('DELETE FROM sms_reconciliations WHERE day = CURDATE()');   // restored only if it was ours; local dev table
    $ctl->prepare('INSERT INTO tenants (company_name, subdomain, db_name, db_username, db_password_encrypted, owner_email, status) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute(['SMSD Test Ltd', 'smsdtest', 'bms_smsdtest', 'u_smsdtest', 'x', 'smsdtest@example.test', 'active']);
    $T = (int)$ctl->lastInsertId();
    smsWalletSetEnabled($T, true);
    $g = smsWalletGive($T, 50, 'SMSD-G1', 'test', 'p8 test');
    if (!$g['ok']) throw new RuntimeException('give failed: ' . $g['message']);

    section('Wiring');
    $w = file_get_contents(ROOT_DIR . '/cron/sms_worker.php');
    ok(strpos($w, 'smsOutboxSyncFromWallet($pdo') !== false && strpos($w, 'smsOutboxSyncFromWallet') < strpos($w, '$s = smsDrainQueue($pdo)'), 'each company\'s worker run copies outcomes into its own log before sending');
    $c = file_get_contents(ROOT_DIR . '/cron/sms_status.php');
    ok(strpos($c, 'smsSettleOutstanding()') !== false && strpos($c, 'smsDeliveryCheck()') !== false && strpos($c, 'smsReconcile()') !== false && strpos($c, 'smsStockCheck()') !== false, 'cron/sms_status.php settles, checks delivery, reconciles and checks stock');
    $out = []; exec('cd ' . escapeshellarg(ROOT_DIR) . ' && ' . (DIRECTORY_SEPARATOR === '\\' ? 'set BMS_SMS_CONFIG=' . escapeshellarg("$tmp/none.php") . '&& ' : 'BMS_SMS_CONFIG=' . escapeshellarg("$tmp/none.php") . ' ') . escapeshellarg(PHP_BINARY) . ' cron/sms_status.php 2>&1', $out, $code);
    ok($code === 0 && strpos(implode("\n", $out), 'not set up') !== false, 'without the server file the status job does nothing', implode("\n", $out));

    section('Delivery reports');
    $o1 = newOutbox('255700000001'); $o2 = newOutbox('255700008888');
    $r1 = smsWalletSend($T, '255700000001', 'SMSD-TEST one', ['outbox_id' => $o1, 'context_type' => 'manual']);
    $r2 = smsWalletSend($T, '255700008888', 'SMSD-TEST two', ['outbox_id' => $o2, 'context_type' => 'manual']);
    ok($r1['ok'] && $r2['ok'], 'two messages sent', [$r1, $r2]);
    foreach ([[$o1, $r1], [$o2, $r2]] as [$o, $r]) smsOutboxMark($pdo, $o, 'sent', ['provider_message_id' => $r['provider_message_id'], 'cost' => $r['charge'], 'segments' => $r['parts']]);
    $bal = smsWalletBalance($T);
    $d = smsDeliveryCheck();
    ok($d['checked'] >= 2 && $d['delivered'] >= 1 && $d['undelivered'] >= 1 && $d['error'] === null, 'NextSMS is asked by message id', $d);
    $m1 = msg($T, $o1); $m2 = msg($T, $o2);
    ok($m1['status'] === 'delivered' && $m1['delivered_at'] !== null, 'a delivered message is marked delivered', $m1);
    ok($m2['status'] === 'undelivered' && stripos((string)$m2['reason'], 'Not delivered') === 0, 'an undeliverable one is marked undelivered, with the reason', $m2);
    ok(smsWalletBalance($T) === $bal, 'the charge stands either way (NextSMS charges on sending)');
    $d2 = smsDeliveryCheck();
    ok(empty(array_filter([msg($T, $o1)['status'] !== 'delivered', msg($T, $o2)['status'] !== 'undelivered'])), 'a second check leaves them as they are', $d2);
    $o5 = newOutbox('255700000005');
    $r5 = smsWalletSend($T, '255700000005', 'SMSD-TEST five', ['outbox_id' => $o5, 'context_type' => 'manual']);
    $ctl->prepare("UPDATE sms_messages SET provider_message_id = 'not-at-nextsms' WHERE tenant_id = ? AND outbox_id = ?")->execute([$T, $o5]);
    smsDeliveryCheck();
    $m5 = msg($T, $o5);
    ok($m5['status'] === 'sent' && $m5['delivery_checked_at'] !== null, 'no report yet: stays sent, asked again later', $m5);
    $n = lines_of($stubLog);
    smsDeliveryCheck();
    ok(!array_filter(array_slice(file($stubLog), $n), fn($l) => strpos($l, 'not-at-nextsms') !== false), 'not asked again within 5 minutes');
    $ctl->prepare("UPDATE sms_messages SET sent_at = NOW() - INTERVAL 49 HOUR, delivery_checked_at = NULL WHERE tenant_id = ? AND outbox_id = ?")->execute([$T, $o5]);
    $n = lines_of($stubLog);
    smsDeliveryCheck();
    ok(!array_filter(array_slice(file($stubLog), $n), fn($l) => strpos($l, 'not-at-nextsms') !== false), 'older than 48 hours: no longer asked');

    section('The company log catches up');
    $sy = smsOutboxSyncFromWallet($pdo, $T);
    ok($sy['delivery'] === 2, 'two delivery reports copied', $sy);
    ok(outboxRow($o1)['delivery_status'] === 'delivered' && outboxRow($o1)['status'] === 'sent', 'delivered in the company\'s own log');
    ok(outboxRow($o2)['delivery_status'] === 'undelivered' && stripos((string)outboxRow($o2)['last_error'], 'Not delivered') === 0, 'not delivered, with the reason, in the company\'s log', outboxRow($o2));
    ok(smsOutboxSyncFromWallet($pdo, $T)['delivery'] === 0, 'a second sync copies nothing again');
    ok(smsOutboxSyncFromWallet($pdo, $T + 100000)['delivery'] === 0 && outboxRow($o1)['delivery_status'] === 'delivered', 'another company\'s id never touches these rows');
    $page = file_get_contents(ROOT_DIR . '/app/constant/communication/sms.php');
    ok(strpos($page, '$msgBadge($m)') !== false && strpos($page, "t('Not delivered')") !== false, 'the company Messages tab shows Delivered / Not delivered');

    section('Unclear answer: settled by reference, never resent');
    touch("$stubLog.lost");
    $o3 = newOutbox('255700000003');
    $bal = smsWalletBalance($T);
    $r3 = smsWalletSend($T, '255700000003', 'SMSD-TEST three', ['outbox_id' => $o3, 'context_type' => 'manual']);
    @unlink("$stubLog.lost");
    ok(!$r3['ok'] && $r3['status'] === 'unknown' && smsWalletBalance($T) === $bal - 1, 'answer lost: unknown, the SMS stay held', $r3);
    $pdo->prepare("UPDATE sms_outbox SET status = 'sending', last_error = 'waiting: no answer' WHERE id = ?")->execute([$o3]);
    $again = smsWalletSend($T, '255700000003', 'SMSD-TEST three', ['outbox_id' => $o3, 'context_type' => 'manual']);
    ok(!$again['ok'] && stripos((string)$again['error'], 'not resent') !== false, 'a retry is refused while the outcome is unknown', $again);
    $s = smsSettleOutstanding();
    ok($s['checked'] === 0 && msg($T, $o3)['status'] === 'unknown', 'not looked up in the first 2 minutes', $s);
    $ctl->prepare('UPDATE sms_messages SET created_at = NOW() - INTERVAL 5 MINUTE WHERE tenant_id = ? AND outbox_id = ?')->execute([$T, $o3]);
    $s = smsSettleOutstanding();
    $m3 = msg($T, $o3);
    ok($s['charged'] === 1 && in_array($m3['status'], ['sent', 'delivered'], true) && (int)$m3['parts'] === 1 && $m3['provider_message_id'] !== null, 'found in NextSMS\'s logs: charged with its own count', [$s, $m3]);
    ok(smsWalletBalance($T) === $bal - 1, 'net cost one SMS: the hold became the charge, nothing twice');
    $sends = array_filter(file($stubLog), function ($l) { $j = json_decode($l, true); return strpos((string)($j['path'] ?? ''), '/text/') !== false && in_array('255700000003', (array)($j['body']['to'] ?? []), true); });
    ok(count($sends) === 1, 'NextSMS received it once (never resent)', count($sends));
    $sy = smsOutboxSyncFromWallet($pdo, $T);
    ok(outboxRow($o3)['status'] === 'sent' && outboxRow($o3)['last_error'] === null, 'the company\'s waiting row becomes sent', [$sy, outboxRow($o3)]);

    section('Never reached NextSMS: released');
    touch("$stubLog.down");
    $o4 = newOutbox('255700000004');
    $bal = smsWalletBalance($T);
    $r4 = smsWalletSend($T, '255700000004', 'SMSD-TEST four', ['outbox_id' => $o4, 'context_type' => 'manual']);
    @unlink("$stubLog.down");
    $pdo->prepare("UPDATE sms_outbox SET status = 'sending', last_error = 'waiting: no answer' WHERE id = ?")->execute([$o4]);
    ok($r4['status'] === 'unknown' && smsWalletBalance($T) === $bal - 1, 'NextSMS down (503): held as unknown', $r4);
    $ctl->prepare('UPDATE sms_messages SET created_at = NOW() - INTERVAL 10 MINUTE WHERE tenant_id = ? AND outbox_id = ?')->execute([$T, $o4]);
    $s = smsSettleOutstanding();
    ok($s['waiting'] === 1 && msg($T, $o4)['status'] === 'unknown', 'not in the logs yet, young: waits (logs may lag)', $s);
    $ctl->prepare('UPDATE sms_messages SET created_at = NOW() - INTERVAL 61 MINUTE WHERE tenant_id = ? AND outbox_id = ?')->execute([$T, $o4]);
    $s = smsSettleOutstanding();
    ok($s['released'] === 1 && msg($T, $o4)['status'] === 'failed' && smsWalletBalance($T) === $bal, 'after an hour with no record: released, the company gets its SMS back', [$s, msg($T, $o4)]);
    smsOutboxSyncFromWallet($pdo, $T);
    ok(outboxRow($o4)['status'] === 'failed' && stripos((string)outboxRow($o4)['last_error'], 'no record') !== false, 'the company\'s row becomes failed, with the reason', outboxRow($o4));

    section('Abandoned hold (a stopped process)');
    touch("$stubLog.lost");
    $o6 = newOutbox('255700000006');
    $bal = smsWalletBalance($T);
    smsWalletSend($T, '255700000006', 'SMSD-TEST six', ['outbox_id' => $o6, 'context_type' => 'manual']);
    @unlink("$stubLog.lost");
    $ctl->prepare("UPDATE sms_messages SET status = 'holding', created_at = NOW() - INTERVAL 10 MINUTE WHERE tenant_id = ? AND outbox_id = ?")->execute([$T, $o6]);
    $s = smsSettleOutstanding();
    ok($s['checked'] === 0 && msg($T, $o6)['status'] === 'holding', 'a hold younger than 15 minutes is left alone (it may still be sending)', $s);
    $ctl->prepare("UPDATE sms_messages SET created_at = NOW() - INTERVAL 20 MINUTE WHERE tenant_id = ? AND outbox_id = ?")->execute([$T, $o6]);
    $s = smsSettleOutstanding();
    ok($s['charged'] === 1 && smsWalletBalance($T) === $bal - 1, 'older: settled by reference (NextSMS had it, so charged once)', $s);
    $l = $ctl->prepare("SELECT COALESCE(SUM(parts),0) FROM sms_ledger WHERE tenant_id = ? AND reference = ?");
    $l->execute([$T, msg($T, $o6)['reference']]);
    ok((int)$l->fetchColumn() === -1, 'its ledger nets to exactly one SMS');

    section('Daily reconciliation');
    file_put_contents("$stubLog.balance", '10000');
    $r = smsReconcile(true);
    ok($r['done'] && $r['row'] === null && stripos($r['message'], 'First check') === 0, 'first run: notes the balance only', $r);
    ok(smsReconcile(false)['done'] === false, 'once a day unless forced');
    sleep(1);
    $ctl->prepare("INSERT INTO sms_messages (reference, tenant_id, outbox_id, paid_by, kind, event, recipient_masked, sender, mode, parts_held, parts, price, cost, status, attempts, sent_at)
                   VALUES ('SMSD-REC1', ?, 9200001, ?, 'manual', 'manual', '2557***001', 'BJP TECH', 'live', 2, 2, 15, 22, 'sent', 1, NOW())")->execute([$T, $T]);
    $tp = smsWalletRecordProviderTopup(500.0, 'SMSD-TOPUP', 'test', 'p8 test');
    ok($tp['ok'], 'a NextSMS top-up recorded', $tp);
    file_put_contents("$stubLog.balance", (string)(10000 + 500 - 22));
    @unlink($capture);
    sleep(1);
    $r = smsReconcile(true);
    ok($r['done'] && $r['row'] && abs((float)$r['row']['gap']) < 0.001 && (int)$r['row']['alerted'] === 0, 'balance fell by exactly the live SMS recorded (after the top-up): no gap, no alert', $r);
    ok((float)$r['row']['topups'] === 500.0 && (float)$r['row']['recorded_cost'] === 22.0 && (float)$r['row']['provider_fall'] === 22.0, 'the day\'s row: fall 22, recorded 22, top-ups 500', $r['row']);
    ok(stripos(alerts($capture), 'reconciliation') === false, 'no alert e-mail');
    $ctl->exec("UPDATE sms_messages SET mode = 'test' WHERE reference = 'SMSD-REC1'");   // not counted again
    file_put_contents("$stubLog.balance", (string)(10478 - 100));
    sleep(1);
    $r = smsReconcile(true);
    ok($r['row'] && abs((float)$r['row']['gap'] - 100) < 0.001 && (int)$r['row']['alerted'] === 0, 'TSh 100 more fell than BMS sent (other systems on the shared account): recorded as used outside BMS, not alerted', $r);
    ok(stripos(alerts($capture), 'reconciliation') === false, 'no alert for use outside BMS');
    file_put_contents("$stubLog.balance", (string)(10378 + 100));     // rose by 100 with no top-up recorded
    sleep(1);
    $r = smsReconcile(true);
    ok($r['row'] && abs((float)$r['row']['gap'] + 100) < 0.001 && (int)$r['row']['alerted'] === 1, 'NextSMS charged TSh 100 less than BMS recorded: alerted', $r);
    ok(stripos(alerts($capture), 'less than BMS recorded') !== false, 'the super admin is alerted (captured, not mailed)', substr(alerts($capture), 0, 300));
    smsWalletSettingSet('sms_reconcile_tolerance', '150');
    file_put_contents("$stubLog.balance", (string)(10478 + 100));
    @unlink($capture);
    sleep(1);
    $r = smsReconcile(true);
    ok($r['row'] && (int)$r['row']['alerted'] === 0 && stripos(alerts($capture), 'reconciliation') === false, 'within the tolerance: no alert', $r);
    ok(count(smsReconciliations()) >= 1, 'the history lists the day');

    section('Stock check');
    @unlink($capture);
    file_put_contents("$stubLog.balance", '100');   // 9 SMS at cost, companies hold more
    $k = smsStockCheck(true);
    ok($k['state'] === 'uncovered' && stripos(alerts($capture), 'not covered') !== false, 'NextSMS holds less than BMS still has from its allocation: alert', [$k, alerts($capture)]);
    ok(smsStockCheck(false)['state'] === 'skipped', 'once a day');
    @unlink($capture);
    file_put_contents("$stubLog.balance", '11000');   // 1000 SMS at cost
    smsPlatformSettingPut('sms_free_stock_alert', '2000');
    $k = smsStockCheck(true);
    ok($k['state'] === 'low' && stripos(alerts($capture), 'stock low') !== false, 'free stock under the alert level: low alert', [$k, alerts($capture)]);
    smsPlatformSettingPut('sms_free_stock_alert', '10');
    @unlink($capture);
    $k = smsStockCheck(true);
    ok($k['state'] === 'ok' && alerts($capture) === '', 'enough: no alert', $k);

    section('The status job, for real');
    file_put_contents("$stubLog.balance", '11000');
    $o7 = newOutbox('255700000007');
    $r7 = smsWalletSend($T, '255700000007', 'SMSD-TEST seven', ['outbox_id' => $o7, 'context_type' => 'manual']);
    $out = []; exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(ROOT_DIR . '/cron/sms_status.php') . ' 2>&1', $out, $code);
    $txt = implode("\n", $out);
    ok($code === 0 && strpos($txt, 'delivery:') !== false && msg($T, $o7)['status'] === 'delivered', 'cron/sms_status.php runs and reads the delivery report', $txt);

    section('Super admin overview');
    $html = route('/sms?tab=overview');
    ok(strpos($html, 'id="reconTable"') !== false && strpos($html, '100.00') !== false && !preg_match('/(Warning:|Notice:|Deprecated:|Fatal error|Uncaught)/', $html), 'the reconciliation table renders with the gap', substr(strip_tags($html), 0, 300));
} catch (Throwable $e) {
    ok(false, 'test crashed: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
}

function lines_of(string $f): int { return is_file($f) ? count(file($f)) : 0; }
