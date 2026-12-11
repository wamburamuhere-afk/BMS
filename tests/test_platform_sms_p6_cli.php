<?php
/**
 * tests/test_platform_sms_p6_cli.php — platform SMS phase 6 (sms_plan.md C): automatic customer messages + staff
 * alerts by SMS, on a throwaway company built from the real template (tests/helpers/mobile_http.inc.php).
 *
 * Real endpoints: process_sale (credit / cash / old sale), receive_payment, save_invoice → review → approve_invoice,
 * record_payment, shop_online_orders (ready), api/sms/sale_receipt.php, rules_api (SMS channel), cron/sms_worker.php.
 * Each switched-on event queues once and is charged once when sent; switched off → nothing; opted-out / no phone →
 * nothing; a company that may not send → nothing, and the business action still succeeds.
 * NextSMS is the local stub only. Everything is removed afterwards.
 *   php tests/test_platform_sms_p6_cli.php
 */
error_reporting(E_ALL & ~E_DEPRECATED);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);

// NextSMS stub + test config BEFORE the company's server starts (it inherits the environment).
$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/bms_sms_p6_' . getmypid();
@mkdir($tmp);
$cfgFile = "$tmp/sms.php"; $stubLog = "$tmp/stub.log";
$port = 18960 + (getmypid() % 9);
file_put_contents($cfgFile, "<?php return ['token' => 'good-token-p6', 'mode' => 'test'];");
putenv("BMS_SMS_CONFIG=$cfgFile"); putenv("BMS_NEXTSMS_BASE=http://127.0.0.1:$port"); putenv("BMS_SMS_ALERT_CAPTURE_FILE=$tmp/alerts.log");
putenv("NEXTSMS_STUB_LOG=$stubLog");
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/tests/_nextsms_stub.php"], [1 => ['file', "$tmp/stub.out", 'a'], 2 => ['file', "$tmp/stub.err", 'a']], $pp, $root);
for ($i = 0; $i < 200; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }

require_once "$root/tests/helpers/mobile_http.inc.php";
require_once "$root/core/sms_wallet.php";
require_once "$root/core/sms_events.php";

$pass = 0; $fail = 0;
function ok($c, $m, $d = '') { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m" . ($d !== '' ? "\n      -> " . substr((string)$d, 0, 600) : '') . "\n"; } }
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

section('Wiring: each hook runs after its commit');
$after = function (string $file, string $needle, string $commit = '$pdo->commit();') use ($src) {
    $s = $src($file); $p = strpos($s, $needle);
    if ($p === false) return false;
    $c = strrpos(substr($s, 0, $p), $commit);
    return $c !== false;
};
ok($after('api/pos/process_sale.php', "smsEventFire(\$pdo, 'credit_sale'"), 'credit sale (process_sale), after commit');
ok(strpos($src('api/pos/process_sale.php'), '!$is_old_sale') !== false, 'a back-dated old sale texts nobody');
ok($after('api/pos/receive_payment.php', "smsEventFire(\$pdo, 'payment_received'"), 'POS payment received, after commit');
ok($after('api/account/record_payment.php', 'smsInvoicePaymentReceived('), 'invoice payment, after commit');
ok($after('api/account/save_receipt.php', 'smsInvoicePaymentReceived('), 'receipt across invoices, after commit');
ok($after('api/account/approve_invoice.php', 'smsInvoiceIssued('), 'invoice issued, after commit');
ok(substr_count($src('api/restaurant/online_orders.php'), 'smsOnlineOrderEvent(') === 2 && substr_count($src('api/stock/shop_online_orders.php'), 'smsOnlineOrderEvent(') === 2, 'online orders: accepted + ready, restaurant and shop');
ok(strpos($src('cron/sms_worker.php'), 'smsEventsScan($pdo)') !== false, 'the worker runs the reminder scan');
ok(strpos($src('core/notify.php'), "'notif:' . \$eventKey") !== false && strpos($src('core/notify.php'), 'notifSmsAllowed($pdo)') !== false, 'notifications have an SMS channel behind the company switch');
ok(strpos($src('api/pos/print_receipt.php'), 'smsReceiptOpen()') !== false && strpos($src('api/pos/print_receipt.php'), "canCreate('sms_alerts') && smsNavSwitchedOn()") !== false
   && strpos($src('api/pos/print_receipt.php'), 'Send this receipt by SMS to which phone number') === false, 'the sale record has "Send by SMS" (a small form, no pop-up) for people allowed to send, once SMS is switched on');

section('Helpers');
ok(smsMoney(12500) === '12,500' && smsMoney(12500.5) === '12,500.50' && smsMoney('7') === '7', 'money: whole shillings without decimals');
ok(!smsScanHourOk(7) && smsScanHourOk(8) && smsScanHourOk(19) && !smsScanHourOk(20) && !smsScanHourOk(0), 'scheduled messages only 08:00-19:59');
ok(smsStepReached(5, [7, 14]) === 0 && smsStepReached(7, [7, 14]) === 7 && smsStepReached(40, [7, 14, 30]) === 30, 'only the largest step reached is sent');

$m = mhStart('smsev');
if (!$m) { ok(true, 'multi-tenancy is off here — live checks skipped'); exit; }
$TID = (int)$m['tid'];
$tok = mhLogin($m);
ok((bool)$tok, 'a fresh company from the template; the owner signs in');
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
$cols = fn($t) => $tp->query("SHOW COLUMNS FROM $t")->fetchAll(PDO::FETCH_COLUMN);
ok(in_array('sms_opt_out', $cols('customers'), true) && in_array('channel_sms', $cols('notification_rules'), true), 'a new company gets customers.sms_opt_out and notification_rules.channel_sms');

$OWNER = (int)$tp->query("SELECT user_id FROM users WHERE username = 'mhowner'")->fetchColumn();
/** Run PHP as the company (signed in as the owner unless $session says otherwise). */
function asCo(string $php, string $session = 'owner'): string {
    global $root, $TID, $OWNER;
    $sess = $session === 'owner'
        ? "\$_SESSION['user_id'] = $OWNER; \$_SESSION['role_id'] = 1; \$_SESSION['is_admin'] = true; \$_SESSION['user_role'] = 'Admin'; \$_SESSION['username'] = 'mhowner';
           \$_SESSION['first_name'] = 'Owner'; \$_SESSION['last_name'] = 'P6'; \$_SESSION['user_lang'] = 'en'; \$_SESSION['scope'] = ['is_admin' => true];"
        : ($session === 'viewer'
            ? "\$_SESSION['user_id'] = $OWNER; \$_SESSION['role_id'] = 987654; \$_SESSION['is_admin'] = false; \$_SESSION['user_role'] = 'Staff'; \$_SESSION['user_lang'] = 'en';
               \$_SESSION['permissions'] = ['pos' => ['view' => true], 'sms_alerts' => ['view' => true, 'create' => false]]; \$_SESSION['scope'] = ['is_admin' => false, 'warehouses' => ['*'], 'projects' => ['*']];"
            : '');
    $f = tempnam(sys_get_temp_dir(), 'smsp6_');
    file_put_contents($f, "<?php\nerror_reporting(E_ALL & ~E_DEPRECATED);\n\$_SERVER['REQUEST_METHOD'] = 'POST';\nrequire '$root/roots.php';\n$sess\nglobal \$pdo;\n" . $php);
    $env = getenv(); $env = is_array($env) ? $env : []; unset($env['HTTP_HOST']); $env['BMS_TENANT_ID'] = (string)$TID;
    $p = proc_open([PHP_BINARY, $f], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p); @unlink($f);
    return trim($o);
}
/** Call a web endpoint as the company: [decoded json or null, raw]. */
function coPost(string $file, array $post, string $session = 'owner', ?string $csrf = 'tok'): array {
    global $root;
    $c = $csrf === null ? "\$_SESSION['csrf_token'] = 'tok';" : "\$_SESSION['csrf_token'] = 'tok'; \$_POST['_csrf'] = " . var_export($csrf, true) . ';';
    $raw = asCo("\$_POST = \$_REQUEST = " . var_export($post, true) . "; $c
        ob_start(); register_shutdown_function(function () { \$o = (string)ob_get_clean(); echo 'HTTP', http_response_code() ?: 200, ' ', \$o; });
        include '$root/$file';", $session);
    $code = preg_match('/HTTP(\d{3}) /', $raw, $mm) ? (int)$mm[1] : 0;
    $p = strpos($raw, '{');
    $j = $p === false ? null : json_decode(substr($raw, $p), true);
    if (!is_array($j)) { $q = strrpos($raw, "\n{"); $j = $q !== false ? json_decode(substr($raw, $q + 1), true) : null; }
    return [is_array($j) ? $j + ['_code' => $code] : null, $raw];
}
$setting = function (string $k, ?string $v) use ($tp) {
    if ($v === null) { $tp->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]); return; }
    $tp->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
$outbox = fn(string $ctx) => $tp->query("SELECT * FROM sms_outbox WHERE context_type = " . $tp->quote($ctx) . " ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

// Wallet: switched on, 200 SMS at TSh 30.
$ctl->exec("INSERT INTO platform_settings (setting_key, setting_value) VALUES ('sms_provider_balance', '1000000') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()");
require_once __DIR__ . '/_sms_alloc_helper.php'; smsTestAllocate(1000);
smsWalletSetEnabled($TID, true);
smsWalletUpdateAccount($TID, ['price' => 30]);
$g = smsWalletGive($TID, 200, 'P6TEST-' . $TID, 'p6', 'p6');
ok($g['ok'] ?? false, 'the company has 200 SMS', json_encode($g));
$setting('sms_lang', 'en');

// Shop, product, shift, customers.
[$c, $w] = mhCall($m, 'POST', '/api/mobile/warehouses/create.php', ['warehouse_name' => 'Main Shop'], $tok);
$WH = (int)($w['warehouse_id'] ?? 0);
[$c, $p] = mhCall($m, 'POST', '/api/mobile/products/create.php', ['product_name' => 'Sugar 1kg', 'selling_price' => 5000, 'cost_price' => 4000,
    'initial_stocks' => [['warehouse_id' => $WH, 'quantity' => 100]]], $tok, true);
$PID = (int)($p['product_id'] ?? 0);
[$c, $s] = mhCall($m, 'POST', '/api/pos/open_shift.php', ['opening_cash' => 0, 'warehouse_id' => $WH], $tok);
ok($WH > 0 && $PID > 0 && !empty($s['success']), 'shop, product with stock and an open shift', json_encode($s));
$mk = function (string $name, ?string $phone, int $opt = 0) use ($tp) {
    $tp->prepare("INSERT INTO customers (customer_name, phone, status, credit_limit, sms_opt_out) VALUES (?, ?, 'active', 10000000, ?)")->execute([$name, $phone, $opt]);
    return (int)$tp->lastInsertId();
};
$CA = $mk('Asha P6', '0712000571'); $CB = $mk('Baraka P6', '0712000572', 1); $CC = $mk('Chausiku P6', null);
$sale = function (array $extra) use ($WH, $PID) {
    $total = 10000;
    return $extra + ['customer_id' => null, 'warehouse_id' => $WH, 'project_id' => null,
        'items' => [['product_id' => $PID, 'quantity' => 2, 'price' => 5000, 'discounted_price' => 5000, 'tax_rate' => 0]],
        'subtotal' => $total, 'discount_percentage' => 0, 'discount_amount' => 0, 'tax' => 0, 'total' => $total,
        'payment_method' => 'cash', 'amount_tendered' => $total, 'change_given' => 0, 'amount_paid' => $total];
};
$credit = fn(int $cust, float $paid = 0) => $sale(['customer_id' => $cust, 'payment_method' => 'credit', 'amount_tendered' => $paid, 'amount_paid' => $paid, 'deposit_method' => 'cash']);

section('Credit sale (process_sale)');
[$c, $r] = mhCall($m, 'POST', '/api/pos/process_sale.php', $credit($CA), $tok, true);
ok($c === 200 && !empty($r['success']), 'a credit sale with the switch off is recorded', json_encode($r));
ok(count($outbox('credit_sale')) === 0, 'switch off → no SMS');
$setting('sms_event_credit_sale', '1');
[$c, $r] = mhCall($m, 'POST', '/api/pos/process_sale.php', $credit($CA, 4000), $tok, true);
$SALE = (int)($r['sale_id'] ?? 0); $RCPT = (string)($r['receipt_number'] ?? '');
$ob = $outbox('credit_sale');
ok($c === 200 && $SALE > 0 && count($ob) === 1, 'switch on → one SMS queued for the credit sale', json_encode([$c, $r, $ob]));
ok($ob && $ob[0]['recipient'] === '255712000571' && (int)$ob[0]['customer_id'] === $CA && (int)$ob[0]['context_id'] === $SALE && $ob[0]['status'] === 'queued',
   'to the customer\'s number, linked to the sale', json_encode($ob[0] ?? []));
ok($ob && strpos($ob[0]['body'], $RCPT) !== false && strpos($ob[0]['body'], 'TSh 10,000') !== false && strpos($ob[0]['body'], 'paid 4,000') !== false && strpos($ob[0]['body'], 'TSh 6,000') !== false && strpos($ob[0]['body'], 'Asha P6') !== false,
   'the text has the receipt, total, paid and balance', $ob[0]['body'] ?? '');
[$c, $r] = mhCall($m, 'POST', '/api/pos/process_sale.php', $sale(['customer_id' => $CA]), $tok, true);
ok($c === 200 && count($outbox('credit_sale')) === 1, 'a cash sale texts nobody');
[$c, $r] = mhCall($m, 'POST', '/api/pos/process_sale.php', $credit($CB), $tok, true);
ok($c === 200 && count($outbox('credit_sale')) === 1, 'a customer who does not want SMS gets none (sale still recorded)');
[$c, $r] = mhCall($m, 'POST', '/api/pos/process_sale.php', $credit($CC), $tok, true);
ok($c === 200 && count($outbox('credit_sale')) === 1, 'a customer without a phone gets none (sale still recorded)');
[$c, $r] = mhCall($m, 'POST', '/api/pos/process_sale.php', $credit($CA) + ['old_sale' => 1, 'sold_at' => date('Y-m-d', strtotime('-1 day')) . ' 10:00'], $tok, true);
ok($c === 200 && count($outbox('credit_sale')) === 1, 'a back-dated old credit sale texts nobody', json_encode($r));
$setting('sms_lang', 'sw');
[$c, $r] = mhCall($m, 'POST', '/api/pos/process_sale.php', $credit($CA), $tok, true);
$ob = $outbox('credit_sale');
ok(count($ob) === 2 && strpos(end($ob)['body'], 'mauzo ya mkopo') !== false, 'Swahili chosen → the Swahili text', end($ob)['body'] ?? '');
$setting('sms_tpl_credit_sale_sw', 'Deni lako {balance} kwa {receipt_no}.');
[$c, $r] = mhCall($m, 'POST', '/api/pos/process_sale.php', $credit($CA), $tok, true);
$ob = $outbox('credit_sale');
ok(count($ob) === 3 && end($ob)['body'] === 'Deni lako 10,000 kwa ' . $r['receipt_number'] . '.', "the company's own text is used", end($ob)['body'] ?? '');
$setting('sms_lang', 'en');

section('Payment received on a credit sale (receive_payment)');
[$c, $r] = mhCall($m, 'POST', '/api/pos/receive_payment.php', ['sale_id' => $SALE, 'amount' => 1000, 'payment_method' => 'cash'], $tok);
ok($c === 200 && !empty($r['success']) && count($outbox('payment_received')) === 0, 'switch off → payment recorded, no SMS', json_encode($r));
$setting('sms_event_payment_received', '1');
[$c, $r] = mhCall($m, 'POST', '/api/pos/receive_payment.php', ['sale_id' => $SALE, 'amount' => 2000, 'payment_method' => 'cash'], $tok);
$ob = $outbox('payment_received');
ok($c === 200 && count($ob) === 1 && strpos($ob[0]['body'], 'TSh 2,000') !== false && strpos($ob[0]['body'], $RCPT) !== false && strpos($ob[0]['body'], 'Balance: TSh 3,000') !== false,
   'switch on → one SMS: amount, receipt, balance left', json_encode([$r, $ob[0]['body'] ?? '']));
smsWalletSetEnabled($TID, false);
[$c, $r] = mhCall($m, 'POST', '/api/pos/receive_payment.php', ['sale_id' => $SALE, 'amount' => 500, 'payment_method' => 'cash'], $tok);
ok($c === 200 && !empty($r['success']) && count($outbox('payment_received')) === 1, 'SMS switched off for the company by the provider → the payment is still recorded, nothing queued', json_encode($r));
smsWalletSetEnabled($TID, true);

section('Invoices (save → review → approve, record payment)');
// Invoices are Smart BMS (full) events; a new company starts as Smart POS.
$setting('sms_event_invoice_issued', '1');
$INV0 = 0;
$setting('pos_simple_mode', '1');
$res = asCo("require_once '$root/core/sms_events.php'; echo smsEventFire(\$pdo, 'invoice_issued', ['customer_id' => $CA, 'dedupe_key' => 'x']);");
ok($res === 'off', 'Smart POS: an invoice event never fires, even with its switch left on', $res);
$setting('pos_simple_mode', '0');
$invoice = function (float $amount, string $due) use ($CA, $WH, $PID) {
    [$r, $GLOBALS['__inv_raw']] = coPost('api/account/save_invoice.php', ['customer_id' => $CA, 'invoice_date' => date('Y-m-d'), 'due_date' => $due, 'currency' => 'TZS',
        'warehouse_id' => $WH, 'notes' => 'P6', 'items' => [['product_name' => 'Consulting', 'description' => 'Service', 'quantity' => 1, 'unit_price' => $amount, 'unit' => 'job', 'tax_rate' => 0, 'discount_percent' => 0]]]);
    return (int)($r['invoice_id'] ?? 0);
};
$INV = $invoice(50000, date('Y-m-d', strtotime('+14 days')));
ok($INV > 0, 'invoice saved', substr((string)($GLOBALS['__inv_raw'] ?? ''), 0, 500));
[$r] = coPost('api/account/review_invoice.php', ['invoice_id' => $INV]);
$setting('sms_event_invoice_issued', '1');
[$r, $raw] = coPost('api/account/approve_invoice.php', ['invoice_id' => $INV]);
$ob = $outbox('invoice_issued');
$num = (string)$tp->query("SELECT invoice_number FROM invoices WHERE invoice_id = $INV")->fetchColumn();
ok(!empty($r['success']) && count($ob) === 1 && strpos($ob[0]['body'], $num) !== false && strpos($ob[0]['body'], 'TSh 50,000') !== false && strpos($ob[0]['body'], date('d/m/Y', strtotime('+14 days'))) !== false,
   'approved → one SMS: number, amount, due date', json_encode([$r, $ob[0]['body'] ?? '', substr($raw, 0, 300)]));
[$r] = coPost('api/account/approve_invoice.php', ['invoice_id' => $INV]);
ok(count($outbox('invoice_issued')) === 1, 'approving again never texts twice');
$bank = (int)asCo("require_once '$root/core/payment_source.php'; echo (int)(cashBankAccounts(\$pdo)[0]['account_id'] ?? 0);");
[$r, $raw] = coPost('api/account/record_payment.php', ['invoice_id' => $INV, 'amount' => 20000, 'payment_date' => date('Y-m-d'), 'payment_method' => 'cash',
    'received_into_account_id' => $bank, 'reference' => 'P6-PAY', 'status' => 'completed']);
$ob = array_values(array_filter($outbox('payment_received'), fn($x) => strpos($x['dedupe_key'], ':pay:') !== false));
ok(!empty($r['success']) && count($ob) === 1 && strpos($ob[0]['body'], $num) !== false && strpos($ob[0]['body'], 'TSh 20,000') !== false && strpos($ob[0]['body'], 'Balance: TSh 30,000') !== false,
   'invoice payment → one SMS: amount, invoice, balance', json_encode([$r, $ob[0]['body'] ?? '', substr($raw, 0, 300)]));

section('Online order ready (shop)');
$setting('pos_simple_mode', '1');   // the online shop is Smart POS
$hasRoo = (bool)$tp->query("SHOW TABLES LIKE 'restaurant_online_orders'")->fetch();
if (!$hasRoo) { ok(false, 'the company has the online orders table'); }
else {
    $ins = function (string $status) use ($tp, $WH) {
        $tp->prepare("INSERT INTO restaurant_online_orders (warehouse_id, order_code, public_ref, customer_name, customer_phone, order_type, status, items_json, subtotal, created_at)
                      VALUES (?, ?, ?, 'Zuhura', '0713000573', 'shop_pickup', ?, '[]', 15000, NOW())")->execute([$WH, 'P6' . random_int(1000, 9999), bin2hex(random_bytes(8)), $status]);
        return (int)$tp->lastInsertId();
    };
    $O1 = $ins('accepted');
    $setting('sms_event_online_order_ready', '1');
    [$r, $raw] = coPost('api/stock/shop_online_orders.php', ['action' => 'ready', 'order_id' => $O1]);
    $ob = $outbox('online_order_ready');
    ok(!empty($r['success']) && count($ob) === 1 && $ob[0]['recipient'] === '255713000573' && strpos($ob[0]['body'], 'Zuhura') !== false,
       'marked ready → one SMS to the number on the order, with the name on the order', json_encode([$r, $ob, substr($raw, 0, 300)]));
    $O2 = $ins('pending');
    $res = asCo("require_once '$root/core/sms_events.php'; echo smsOnlineOrderEvent(\$pdo, $O2, 'accepted');");
    ok($res === 'off', 'accepted with its switch off → nothing', $res);
    $setting('sms_event_online_order_accepted', '1');
    $res = asCo("require_once '$root/core/sms_events.php'; echo smsOnlineOrderEvent(\$pdo, $O2, 'accepted'), ',', smsOnlineOrderEvent(\$pdo, $O2, 'accepted');");
    ok($res === 'queued,duplicate', 'accepted with its switch on → once', $res);
}

section('Receipt from the sale record (api/sms/sale_receipt.php)');
[$r] = coPost('api/sms/sale_receipt.php', ['sale_id' => $SALE], 'none');
ok($r && $r['_code'] === 401, 'signed out → 401');
[$r] = coPost('api/sms/sale_receipt.php', ['sale_id' => $SALE], 'owner', 'bad');
ok($r && $r['_code'] === 419, 'wrong CSRF token → 419');
[$r] = coPost('api/sms/sale_receipt.php', ['sale_id' => $SALE], 'viewer');
ok($r && $r['_code'] === 403, 'a user who may not send SMS → 403', json_encode($r));
[$r] = coPost('api/sms/sale_receipt.php', ['sale_id' => 99999999]);
ok($r && $r['_code'] === 404, 'unknown sale → 404');
$before = smsWalletBalance($TID);
[$r, $raw] = coPost('api/sms/sale_receipt.php', ['sale_id' => $SALE]);
$ob = $outbox('sale_receipt');
ok($r && !empty($r['success']) && count($ob) === 1 && $ob[0]['status'] === 'sent' && strpos($ob[0]['body'], $RCPT) !== false && smsWalletBalance($TID) === $before - 1,
   'sent now to the customer, 1 SMS paid', json_encode([$r, $ob, substr($raw, 0, 300)]));
[$r] = coPost('api/sms/sale_receipt.php', ['sale_id' => $SALE]);
ok($r && empty($r['success']) && count($outbox('sale_receipt')) === 1, 'a double click sends once');
[$r] = coPost('api/sms/sale_receipt.php', ['sale_id' => $SALE, 'phone' => '0754000574']);
$ob = $outbox('sale_receipt');
ok($r && !empty($r['success']) && count($ob) === 2 && $ob[1]['recipient'] === '255754000574', 'or to another number typed by staff');
$optSale = (int)$tp->query("SELECT sale_id FROM pos_sales WHERE customer_id = $CB ORDER BY sale_id DESC LIMIT 1")->fetchColumn();
[$r] = coPost('api/sms/sale_receipt.php', ['sale_id' => $optSale]);
ok($r && empty($r['success']) && strpos($r['message'], 'asked not to receive') !== false, 'a customer who does not want SMS is refused');

section('Reminders and overdue invoices (scan)');
$setting('pos_simple_mode', '0');   // overdue invoices are Smart BMS
$setting('sms_credit_reminder_days', '7,14');
$tp->exec("UPDATE pos_sales SET sale_date = NOW() - INTERVAL 10 DAY WHERE sale_id = $SALE");
$scan = fn() => json_decode(asCo("require_once '$root/core/sms_events.php'; echo json_encode(smsEventsScan(\$pdo, true));"), true);
$s1 = $scan();
ok(($s1['reason'] ?? '') === 'off' && count($outbox('credit_reminder')) === 0, 'switches off → the scan does nothing', json_encode($s1));
$setting('sms_event_credit_reminder', '1');
$s1 = $scan();
$ob = $outbox('credit_reminder');
$mine = array_values(array_filter($ob, fn($x) => (int)$x['context_id'] === $SALE));
ok(count($mine) === 1 && strpos($mine[0]['dedupe_key'], "credit_reminder:$SALE:7") !== false && strpos($mine[0]['body'], 'TSh 2,500') !== false && strpos($mine[0]['body'], '10 days') !== false,
   'a 10-day-old unpaid credit sale gets the 7-day reminder with what is still owed', json_encode([$s1, $mine]));
$othersBefore = count($ob);
$s2 = $scan();
ok(count($outbox('credit_reminder')) === $othersBefore, 'the next scan sends nothing more for the same step', json_encode($s2));
$tp->exec("UPDATE pos_sales SET sale_date = NOW() - INTERVAL 20 DAY WHERE sale_id = $SALE");
$scan();
$mine = array_values(array_filter($outbox('credit_reminder'), fn($x) => (int)$x['context_id'] === $SALE));
ok(count($mine) === 2 && strpos($mine[1]['dedupe_key'], ":$SALE:14") !== false, 'at 20 days the 14-day reminder goes, once');
mhCall($m, 'POST', '/api/pos/receive_payment.php', ['sale_id' => $SALE, 'amount' => 2500, 'payment_method' => 'cash'], $tok);
$tp->exec("UPDATE pos_sales SET sale_date = NOW() - INTERVAL 40 DAY WHERE sale_id = $SALE");
$setting('sms_credit_reminder_days', '7,14,30');
$scan();
$mine = array_values(array_filter($outbox('credit_reminder'), fn($x) => (int)$x['context_id'] === $SALE));
ok(count($mine) === 2, 'a paid sale gets no more reminders');
$INV2 = $invoice(30000, date('Y-m-d', strtotime('-8 days')));
coPost('api/account/review_invoice.php', ['invoice_id' => $INV2]);
coPost('api/account/approve_invoice.php', ['invoice_id' => $INV2]);
$setting('sms_event_invoice_overdue', '1');
$s3 = $scan();
$ob = array_values(array_filter($outbox('invoice_overdue'), fn($x) => (int)$x['context_id'] === $INV2));
ok(count($ob) === 1 && strpos($ob[0]['body'], '8 days overdue') !== false && strpos($ob[0]['body'], 'TSh 30,000') !== false, 'an invoice 8 days past due gets one overdue SMS', json_encode([$s3, $ob, $tp->query("SELECT invoice_id, status, due_date, grand_total, paid_amount, customer_id FROM invoices WHERE invoice_id = $INV2")->fetch(PDO::FETCH_ASSOC)]));
ok(count(array_filter($outbox('invoice_overdue'), fn($x) => (int)$x['context_id'] === $INV)) === 0, 'an invoice not yet due gets none');
$gate = asCo("require_once '$root/core/sms_events.php'; \$a = smsEventsScan(\$pdo); \$b = smsEventsScan(\$pdo); echo json_encode([\$a['reason'], \$b['reason']]);");
$g = json_decode($gate, true);
ok(smsScanHourOk() ? ($g[1] === 'already ran this hour') : ($g[0] === 'outside sending hours' && $g[1] === 'outside sending hours'), 'without force: once an hour, and never outside sending hours', $gate);

section('Staff alerts by SMS (notify.php)');
$ev = (string)$tp->query("SELECT event_key FROM notification_events WHERE is_active = 1 ORDER BY event_key LIMIT 1")->fetchColumn();
$tp->prepare("UPDATE users SET phone = '0715000575' WHERE user_id = ?")->execute([$OWNER]);
[$r] = coPost('api/notifications/rules_api.php', ['action' => 'save', 'event_key' => $ev, 'target_type' => 'user', 'target_id' => $OWNER, 'channel_inapp' => 1, 'channel_sms' => 1]);
$rule = $tp->query("SELECT * FROM notification_rules WHERE event_key = " . $tp->quote($ev) . " AND target_type = 'user' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
ok(!empty($r['success']) && $rule && (int)$rule['channel_sms'] === 1, 'a rule can tick SMS (rules page API)', json_encode($r));
[$r] = coPost('api/notifications/rules_api.php', ['action' => 'save', 'event_key' => $ev, 'target_type' => 'admins', 'channel_sms' => 1]);
ok(!empty($r['success']), 'SMS alone counts as a channel');
$disp = fn(string $suffix) => json_decode(asCo("require_once '$root/core/notify.php'; echo json_encode(dispatchEvent(\$pdo, " . var_export($ev, true) . ", ['title' => 'Stock low', 'message' => 'Sugar is running out', 'dedupe_suffix' => " . var_export($suffix, true) . "]));"), true);
$d = $disp('a');
ok(($d['texted'] ?? null) === 0 && count($outbox('notif:' . $ev)) === 0, 'company switch "Staff alerts by SMS" off → no SMS (in-app still works)', json_encode($d));
$setting('sms_event_staff_alerts', '1');
$d = $disp('b');
$ob = $outbox('notif:' . $ev);
ok(($d['texted'] ?? null) === 1 && count($ob) === 1 && $ob[0]['recipient'] === '255715000575' && $ob[0]['body'] === 'Stock low: Sugar is running out', 'switch on → one SMS to the staff member\'s phone', json_encode([$d, $ob]));
$d = $disp('b');
ok(count($outbox('notif:' . $ev)) === 1, 'the same alert is never texted twice');
$tp->prepare("UPDATE users SET phone = NULL WHERE user_id = ?")->execute([$OWNER]);
$d = $disp('c');
ok(count($outbox('notif:' . $ev)) === 1, 'staff without a phone get no SMS');

section('Sending and charging (cron/sms_worker.php)');
$queued = (int)$tp->query("SELECT COUNT(*) FROM sms_outbox WHERE status = 'queued'")->fetchColumn();
$parts  = (int)$tp->query("SELECT COALESCE(SUM(segments),0) FROM sms_outbox WHERE status = 'queued'")->fetchColumn();
$before = smsWalletBalance($TID);
$o = asCo("include '$root/cron/sms_worker.php';", 'none');
$sent = (int)$tp->query("SELECT COUNT(*) FROM sms_outbox WHERE status = 'sent'")->fetchColumn();
ok($queued > 5 && (int)$tp->query("SELECT COUNT(*) FROM sms_outbox WHERE status = 'queued'")->fetchColumn() === 0, "the worker sent every queued message ($queued)", $o);
ok(smsWalletBalance($TID) === $before - $parts, "each was charged once ($parts SMS)", json_encode([$before, smsWalletBalance($TID), $parts, $o]));
$o2 = asCo("include '$root/cron/sms_worker.php';", 'none');
ok(smsWalletBalance($TID) === $before - $parts, 'a second run charges nothing more');
$charges = (int)$ctl->query("SELECT COUNT(*) FROM sms_ledger WHERE tenant_id = $TID AND type = 'charge'")->fetchColumn();
ok($charges === $sent, 'one charge per sent message in the ledger', "$charges vs $sent");
