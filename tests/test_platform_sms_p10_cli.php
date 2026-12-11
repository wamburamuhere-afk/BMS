<?php
/**
 * tests/test_platform_sms_p10_cli.php — platform SMS phase 10: SMS for the app (api/mobile/sms.php: status, messages,
 * preview, send, receipt, reminder) and the staff credit reminder (api/sms/credit_reminder.php), over real HTTP with a
 * Bearer token on a throwaway company from the real template. NextSMS is the local stub. Everything is removed.
 *   php tests/test_platform_sms_p10_cli.php
 */
error_reporting(E_ALL & ~E_DEPRECATED);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/bms_sms_p10_' . getmypid();
@mkdir($tmp);
$cfgFile = "$tmp/sms.php"; $stubLog = "$tmp/stub.log";
$port = 18920 + (getmypid() % 9);
file_put_contents($cfgFile, "<?php return ['token' => 'good-token-p10', 'mode' => 'test'];");
putenv("BMS_SMS_CONFIG=$cfgFile"); putenv("BMS_NEXTSMS_BASE=http://127.0.0.1:$port"); putenv("BMS_SMS_ALERT_CAPTURE_FILE=$tmp/alerts.log");
putenv("NEXTSMS_STUB_LOG=$stubLog");
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/tests/_nextsms_stub.php"], [1 => ['file', "$tmp/stub.out", 'a'], 2 => ['file', "$tmp/stub.err", 'a']], $pp, $root);
for ($i = 0; $i < 200; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }

require_once "$root/tests/helpers/mobile_http.inc.php";
require_once "$root/core/sms_wallet.php";

$pass = 0; $fail = 0;
function ok($c, $m, $d = '') { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m" . ($d !== '' ? "\n      -> " . substr(is_string($d) ? $d : json_encode($d), 0, 700) : '') . "\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }
$CLEANUPS = [];
register_shutdown_function(function () {
    global $pass, $fail, $CLEANUPS; static $done = false; if ($done) return; $done = true;
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { $fail++; echo "  \u{2717} the test crashed: {$err['message']} ({$err['file']}:{$err['line']})\n"; }
    foreach (array_reverse($CLEANUPS) as $fn) { try { $fn(); } catch (Throwable $e) { echo "cleanup error: {$e->getMessage()}\n"; } }
    mhStopAll();
    echo "\n" . ($fail === 0 ? "ALL $pass PASSED" : "$fail FAILED, $pass passed") . "\n";
    if (function_exists('smsTestAllocationsCleanup')) smsTestAllocationsCleanup();
    exit($fail === 0 ? 0 : 1);
});
$CLEANUPS[] = function () use ($stub, $tmp) { if (is_resource($stub)) { proc_terminate($stub); proc_close($stub); } array_map('unlink', glob("$tmp/*") ?: []); @rmdir($tmp); };
$src = fn($f) => (string)file_get_contents("$root/$f");

section('Wiring');
ok(strpos($src('api/mobile/sms.php'), "mobileBearerAuth()") !== false && strpos($src('api/mobile/sms.php'), "canView('sms_alerts')") !== false, 'the app endpoint: Bearer token, view right');
ok(smsKindFor('reminder')[0] === 'manual', 'a staff reminder is a manual SMS (it does not need the automatic switch)');
ok(strpos($src('api/sms/credit_reminder.php'), 'csrf_check()') !== false && strpos($src('api/sms/credit_reminder.php'), "userCan('warehouse'") !== false && strpos($src('api/sms/credit_reminder.php'), "canCreate('sms_alerts')") !== false, 'the reminder endpoint: CSRF, shop scope, send right');

$m = mhStart('smsmb');
if (!$m) { ok(true, 'multi-tenancy is off here — live checks skipped'); exit; }
$TID = (int)$m['tid'];
$tok = mhLogin($m);
ok((bool)$tok, 'a fresh company; the owner signs in on the app');
$tp = mhTenantPdo($m);
$ctl = getControlPdo();
$snapPS = $ctl->query("SELECT setting_key, setting_value FROM platform_settings WHERE setting_key LIKE 'sms%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$CLEANUPS[] = function () use ($ctl, $TID, $snapPS) {
    foreach (['sms_ledger', 'sms_messages', 'sms_requests', 'sms_notices', 'sms_accounts'] as $t) {
        try { $ctl->prepare("DELETE FROM $t WHERE tenant_id = ?")->execute([$TID]); } catch (Throwable $e) {}
    }
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key LIKE 'sms%'");
    $st = $ctl->prepare('INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?)');
    foreach ($snapPS as $k => $v) $st->execute([$k, $v]);
};
$api = fn(string $method, array $data = [], ?string $t = 'own') => mhCall($m, $method, $method === 'GET' ? '/api/mobile/sms.php?' . http_build_query($data) : '/api/mobile/sms.php', $method === 'GET' ? [] : $data, $t === 'own' ? $tok : $t, true);
$uuid = fn() => sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));

section('Guards');
[$c, $r] = $api('GET', ['action' => 'status'], null);
ok($c === 401, 'no token: 401', json_encode([$c, $r]));
[$c, $r] = $api('GET', ['action' => 'nothing']);
ok($c === 400, 'unknown action: 400');
[$c, $r] = $api('POST', ['action' => 'drop_everything']);
ok($c === 400, 'unknown POST action: 400');

section('Status');
[$c, $r] = $api('GET', ['action' => 'status']);
ok($c === 200 && $r['data']['available'] === true && $r['data']['enabled'] === false && $r['data']['can_send'] === false, 'SMS not switched on yet: enabled false, can_send false', json_encode($r));
ok(!array_key_exists('pending', $r['data']) && !array_key_exists('tenant_id', $r['data']), 'only what the app needs');
$ctl->exec("INSERT INTO platform_settings (setting_key, setting_value) VALUES ('sms_provider_balance', '1000000') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()");
require_once __DIR__ . '/_sms_alloc_helper.php'; smsTestAllocate(1000);
smsWalletSetEnabled($TID, true);
smsWalletUpdateAccount($TID, ['price' => 25]);
smsWalletGive($TID, 20, 'P10TEST-' . $TID, 'p10', 'p10');
[$c, $r] = $api('GET', ['action' => 'status']);
ok($c === 200 && $r['data']['enabled'] && $r['data']['balance'] === 20 && (float)$r['data']['price'] === 25.0 && $r['data']['can_send'] && $r['data']['test_mode'] === true, 'switched on: balance 20, price 25, can send, test mode', json_encode($r));

section('Preview and send');
$tp->prepare("INSERT INTO customers (customer_name, phone, status, credit_limit, sms_opt_out) VALUES ('Asha Mb', '0712000981', 'active', 1000000, 0), ('Baraka Mb', '0712000982', 'active', 1000000, 1)")->execute();
$CA = (int)$tp->query("SELECT customer_id FROM customers WHERE customer_name = 'Asha Mb'")->fetchColumn();
$CB = (int)$tp->query("SELECT customer_id FROM customers WHERE customer_name = 'Baraka Mb'")->fetchColumn();
[$c, $r] = $api('POST', ['action' => 'preview', 'body' => 'Karibu dukani']);
ok($c === 200 && $r['success'] && $r['parts'] === 1 && strpos($r['text'], ': Karibu dukani') !== false && (float)$r['cost'] === 25.0, 'preview: text as sent, 1 SMS, TSh 25', json_encode($r));
$U = $uuid();
[$c, $r] = $api('POST', ['action' => 'send', 'customer_id' => $CA, 'body' => 'Karibu dukani leo', 'client_uuid' => $U]);
ok($c === 200 && $r['success'] && smsWalletBalance($TID) === 19, 'send to a customer: sent now, 1 SMS charged', json_encode([$c, $r]));
[$c, $r] = $api('POST', ['action' => 'send', 'customer_id' => $CA, 'body' => 'Karibu dukani leo', 'client_uuid' => $U]);
ok($c === 200 && !empty($r['idempotent']) && smsWalletBalance($TID) === 19, 'the same client_uuid again: the stored answer, nothing sent twice', json_encode($r));
[$c, $r] = $api('POST', ['action' => 'send', 'customer_id' => $CB, 'body' => 'Hello']);
ok($c === 422 && stripos($r['message'], 'not to receive') !== false, 'a customer who asked for no SMS: 422', json_encode([$c, $r]));
[$c, $r] = $api('POST', ['action' => 'send', 'to' => '123', 'body' => 'Hello']);
ok($c === 422, 'an invalid number: 422');

section('Receipt and reminder');
[$c, $w] = mhCall($m, 'POST', '/api/mobile/warehouses/create.php', ['warehouse_name' => 'Main Shop'], $tok);
$WH = (int)($w['warehouse_id'] ?? 0);
[$c, $p] = mhCall($m, 'POST', '/api/mobile/products/create.php', ['product_name' => 'Soap', 'selling_price' => 2000, 'cost_price' => 1500,
    'initial_stocks' => [['warehouse_id' => $WH, 'quantity' => 50]]], $tok, true);
$PID = (int)($p['product_id'] ?? 0);
mhCall($m, 'POST', '/api/pos/open_shift.php', ['opening_cash' => 0, 'warehouse_id' => $WH], $tok);
$sale = fn(int $cust, string $method) => ['customer_id' => $cust, 'warehouse_id' => $WH, 'project_id' => null,
    'items' => [['product_id' => $PID, 'quantity' => 3, 'price' => 2000, 'discounted_price' => 2000, 'tax_rate' => 0]],
    'subtotal' => 6000, 'discount_percentage' => 0, 'discount_amount' => 0, 'tax' => 0, 'total' => 6000, 'payment_method' => $method,
    'amount_tendered' => $method === 'credit' ? 1000 : 6000, 'change_given' => 0, 'amount_paid' => $method === 'credit' ? 1000 : 6000, 'deposit_method' => 'cash'];
[$c, $cash] = mhCall($m, 'POST', '/api/pos/process_sale.php', $sale($CA, 'cash'), $tok, true);
[$c, $cred] = mhCall($m, 'POST', '/api/pos/process_sale.php', $sale($CA, 'credit'), $tok, true);
[$c, $credB] = mhCall($m, 'POST', '/api/pos/process_sale.php', $sale($CB, 'credit'), $tok, true);
ok(!empty($cash['success']) && !empty($cred['success']) && !empty($credB['success']), 'a cash sale and two credit sales', json_encode([$cash, $cred, $credB]));
[$c, $r] = $api('POST', ['action' => 'receipt', 'sale_id' => (int)$cash['sale_id']]);
$last = $tp->query("SELECT * FROM sms_outbox ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok($c === 200 && $r['success'] && $last['context_type'] === 'sale_receipt' && strpos($last['body'], (string)$cash['receipt_number']) !== false && $last['status'] === 'sent', 'receipt by SMS: sent, with the receipt number', json_encode([$c, $r, $last]));
$tp->exec("DELETE FROM system_settings WHERE setting_key = 'sms_event_credit_reminder'");
[$c, $r] = $api('POST', ['action' => 'reminder', 'sale_id' => (int)$cred['sale_id']]);
$last = $tp->query("SELECT * FROM sms_outbox ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok($c === 200 && $r['success'] && $last['context_type'] === 'reminder' && $last['status'] === 'sent', 'reminder: sent now, even with automatic reminders off', json_encode([$c, $r, $last]));
ok(strpos($last['body'], '5,000') !== false && strpos($last['body'], (string)$cred['receipt_number']) !== false && strpos($last['body'], 'Asha Mb') !== false, 'the reminder says what is still owed (5,000) and the receipt', $last['body']);
ok((float)($r['balance_due'] ?? 0) === 5000.0, 'the answer carries the balance due');
[$c, $r] = $api('POST', ['action' => 'reminder', 'sale_id' => (int)$cash['sale_id']]);
ok($c === 422 && stripos($r['message'], 'Nothing is owed') !== false, 'a paid sale: nothing is owed (422)', json_encode([$c, $r]));
[$c, $r] = $api('POST', ['action' => 'reminder', 'sale_id' => (int)$credB['sale_id']]);
ok($c === 422 && stripos($r['message'], 'not to receive') !== false, 'a customer who asked for no SMS: refused', json_encode([$c, $r]));
[$c, $r] = $api('POST', ['action' => 'reminder', 'sale_id' => 99999999]);
ok($c === 404, 'an unknown sale: 404');
$before = smsWalletBalance($TID);
[$c, $r] = $api('POST', ['action' => 'reminder', 'sale_id' => (int)$cred['sale_id']]);
ok($c >= 400 && smsWalletBalance($TID) === $before, 'a second tap within the same minute sends once', json_encode([$c, $r]));

section('Messages');
[$c, $r] = $api('GET', ['action' => 'messages', 'limit' => 10]);
$kinds = array_column($r['data'] ?? [], 'kind');
ok($c === 200 && count($r['data']) >= 3 && in_array('reminder', $kinds, true) && in_array('sale_receipt', $kinds, true) && in_array('manual', $kinds, true), 'the log lists the sends, newest first', json_encode($r));
$one = $r['data'][0] ?? [];
ok(isset($one['id'], $one['to'], $one['status'], $one['sms'], $one['created_at']) && array_key_exists('delivery', $one), 'each row: id, to, status, delivery, SMS, time', json_encode($one));
[$c, $r] = $api('GET', ['action' => 'messages', 'status' => 'failed']);
ok($c === 200 && !array_filter($r['data'], fn($x) => $x['status'] !== 'failed'), 'filter by status');
smsWalletSetEnabled($TID, false);
[$c, $r] = $api('POST', ['action' => 'send', 'customer_id' => $CA, 'body' => 'Again']);
ok($c === 422 && smsWalletBalance($TID) === $before, 'SMS switched off by the provider: refused, nothing charged', json_encode([$c, $r]));
