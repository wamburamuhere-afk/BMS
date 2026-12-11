<?php
/**
 * tests/test_platform_sms_p9_cli.php — platform SMS phase 9: bulk SMS (core/sms_bulk.php, api/sms/company.php
 * bulk_preview / bulk_send / bulk_cancel, the Bulk tab). On a throwaway company from the real template.
 *
 * Audiences (all, who owes with days, bought in N days, group, hand-picked), shop narrowing and a non-admin's shop
 * scope, skipped reasons, placeholders, preview = charged (the worker charges exactly the previewed SMS), the
 * changed-list guard, refusals (balance, too long), scheduling and the 08:00-20:00 rule, cancelling, campaign link.
 * NextSMS is the local stub only. Everything is removed afterwards.
 *   php tests/test_platform_sms_p9_cli.php
 */
error_reporting(E_ALL & ~E_DEPRECATED);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/bms_sms_p9_' . getmypid();
@mkdir($tmp);
$cfgFile = "$tmp/sms.php"; $stubLog = "$tmp/stub.log";
$port = 18930 + (getmypid() % 9);
file_put_contents($cfgFile, "<?php return ['token' => 'good-token-p9', 'mode' => 'test'];");
putenv("BMS_SMS_CONFIG=$cfgFile"); putenv("BMS_NEXTSMS_BASE=http://127.0.0.1:$port"); putenv("BMS_SMS_ALERT_CAPTURE_FILE=$tmp/alerts.log");
putenv("NEXTSMS_STUB_LOG=$stubLog");
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/tests/_nextsms_stub.php"], [1 => ['file', "$tmp/stub.out", 'a'], 2 => ['file', "$tmp/stub.err", 'a']], $pp, $root);
for ($i = 0; $i < 200; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }

require_once "$root/tests/helpers/mobile_http.inc.php";
require_once "$root/core/sms_wallet.php";
require_once "$root/core/sms_bulk.php";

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

section('Wiring and helpers');
ok(strpos($src('core/sms_outbox.php'), "context_type <> 'bulk_sms'") !== false, 'the worker holds due bulk SMS outside 08:00-20:00');
ok(strpos($src('api/sms/company.php'), "case 'bulk_send':") !== false && strpos($src('api/sms/company.php'), "unset(\$pv['targets'])") !== false, 'bulk actions in the SMS API; recipients\' texts never go to the browser');
$at = fn(string $eat) => (new DateTimeImmutable($eat, new DateTimeZone('Africa/Dar_es_Salaam')))->getTimestamp();
ok(!smsBulkHoursOk($at('2026-12-10 07:59')) && smsBulkHoursOk($at('2026-12-10 08:00')) && smsBulkHoursOk($at('2026-12-10 19:59')) && !smsBulkHoursOk($at('2026-12-10 20:00')), 'sending hours 08:00-20:00 East Africa Time, whatever the server zone');
ok(smsBulkPlaceholders('owes') === ['customer_name', 'company_name', 'balance', 'days'] && smsBulkPlaceholders('all') === ['customer_name', 'company_name'], 'placeholders: balance and days only for who owes');

$m = mhStart('smsbk');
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
$OWNER = (int)$tp->query("SELECT user_id FROM users WHERE username = 'mhowner'")->fetchColumn();
$SCOPE_WH = 0;
function asCo(string $php, string $session = 'owner'): string {
    global $root, $TID, $OWNER, $SCOPE_WH;
    $sess = $session === 'owner'
        ? "\$_SESSION['user_id'] = $OWNER; \$_SESSION['role_id'] = 1; \$_SESSION['is_admin'] = true; \$_SESSION['user_role'] = 'Admin'; \$_SESSION['username'] = 'mhowner';
           \$_SESSION['first_name'] = 'Owner'; \$_SESSION['last_name'] = 'P9'; \$_SESSION['user_lang'] = 'en'; \$_SESSION['scope'] = ['is_admin' => true];"
        : ($session === 'viewer'
            ? "\$_SESSION['user_id'] = $OWNER; \$_SESSION['role_id'] = 987654; \$_SESSION['is_admin'] = false; \$_SESSION['user_role'] = 'Staff'; \$_SESSION['user_lang'] = 'en';
               \$_SESSION['permissions'] = ['sms_alerts' => ['view' => true, 'create' => false]]; \$_SESSION['scope'] = ['is_admin' => false, 'warehouses' => ['*'], 'projects' => ['*']];"
            : "\$_SESSION['user_id'] = $OWNER; \$_SESSION['role_id'] = 987654; \$_SESSION['is_admin'] = false; \$_SESSION['user_role'] = 'Staff'; \$_SESSION['user_lang'] = 'en';
               \$_SESSION['permissions'] = ['sms_alerts' => ['view' => true, 'create' => true]]; \$_SESSION['scope'] = ['is_admin' => false, 'warehouses' => [$SCOPE_WH], 'projects' => ['*']];");
    $f = tempnam(sys_get_temp_dir(), 'smsp9_');
    file_put_contents($f, "<?php\nerror_reporting(E_ALL & ~E_DEPRECATED);\n\$_SERVER['REQUEST_METHOD'] = 'POST';\nrequire '$root/roots.php';\n$sess\nglobal \$pdo;\n" . $php);
    $env = getenv(); $env = is_array($env) ? $env : []; unset($env['HTTP_HOST']); $env['BMS_TENANT_ID'] = (string)$TID;
    $p = proc_open([PHP_BINARY, $f], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
    $o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p); @unlink($f);
    return trim($o);
}
function api(array $post, string $session = 'owner', ?string $csrf = 'tok'): array {
    global $root;
    $c = $csrf === null ? "\$_SESSION['csrf_token'] = 'tok';" : "\$_SESSION['csrf_token'] = 'tok'; \$_POST['_csrf'] = " . var_export($csrf, true) . ';';
    $raw = asCo("\$_POST = \$_REQUEST = " . var_export($post, true) . "; $c
        ob_start(); register_shutdown_function(function () { \$o = (string)ob_get_clean(); echo 'HTTP', http_response_code() ?: 200, ' ', \$o; });
        include '$root/api/sms/company.php';", $session);
    $code = preg_match('/HTTP(\d{3}) /', $raw, $mm) ? (int)$mm[1] : 0;
    $p = strpos($raw, '{');
    $j = $p === false ? null : json_decode(substr($raw, $p), true);
    return is_array($j) ? $j + ['_code' => $code, '_raw' => $raw] : ['success' => null, '_code' => $code, '_raw' => $raw];
}
$setting = function (string $k, ?string $v) use ($tp) {
    if ($v === null) { $tp->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]); return; }
    $tp->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
};
$bulkRows = fn() => $tp->query("SELECT * FROM sms_outbox WHERE context_type = 'bulk_sms' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

// Wallet: on, 100 SMS at TSh 30.
$ctl->exec("INSERT INTO platform_settings (setting_key, setting_value) VALUES ('sms_provider_balance', '1000000') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()");
require_once __DIR__ . '/_sms_alloc_helper.php'; smsTestAllocate(1000);
smsWalletSetEnabled($TID, true);
smsWalletUpdateAccount($TID, ['price' => 30]);
$g = smsWalletGive($TID, 100, 'P9TEST-' . $TID, 'p9', 'p9');
ok($g['ok'] ?? false, 'the company has 100 SMS', $g);

// Two shops, a product in both, shifts; customers.
$wh = function (string $name) use ($m, $tok) { [$c, $w] = mhCall($m, 'POST', '/api/mobile/warehouses/create.php', ['warehouse_name' => $name], $tok); return (int)($w['warehouse_id'] ?? 0); };
$WH1 = $wh('Shop One'); $WH2 = $wh('Shop Two');
[$c, $p] = mhCall($m, 'POST', '/api/mobile/products/create.php', ['product_name' => 'Rice 1kg', 'selling_price' => 5000, 'cost_price' => 4000,
    'initial_stocks' => [['warehouse_id' => $WH1, 'quantity' => 100], ['warehouse_id' => $WH2, 'quantity' => 100]]], $tok, true);
$PID = (int)($p['product_id'] ?? 0);
[$c, $s] = mhCall($m, 'POST', '/api/pos/open_shift.php', ['opening_cash' => 0, 'warehouse_id' => $WH1], $tok);
ok($WH1 > 0 && $WH2 > 0 && $PID > 0 && !empty($s['success']), 'two shops, a product with stock, an open shift', $s);
$tp->exec("DELETE FROM customers WHERE status <> 'deleted' AND customer_id NOT IN (SELECT DISTINCT customer_id FROM pos_sales WHERE customer_id IS NOT NULL)");   // template walk-ins
$mk = function (string $name, ?string $phone, int $opt = 0) use ($tp) {
    $tp->prepare("INSERT INTO customers (customer_name, phone, status, credit_limit, sms_opt_out) VALUES (?, ?, 'active', 10000000, ?)")->execute([$name, $phone, $opt]);
    return (int)$tp->lastInsertId();
};
$CA = $mk('Asha Bk', '0712000901'); $CB = $mk('Baraka Bk', '0712000902', 1); $CC = $mk('Chausiku Bk', null);
$CD = $mk('Daudi Bk', '0712000904'); $CE = $mk('Eliya Bk', '0712000905'); $CF = $mk('Fatma Bk', '12');
$sale = function (int $cust, int $whId, string $method) use ($PID) {
    return ['customer_id' => $cust, 'warehouse_id' => $whId, 'project_id' => null,
        'items' => [['product_id' => $PID, 'quantity' => 2, 'price' => 5000, 'discounted_price' => 5000, 'tax_rate' => 0]],
        'subtotal' => 10000, 'discount_percentage' => 0, 'discount_amount' => 0, 'tax' => 0, 'total' => 10000,
        'payment_method' => $method, 'amount_tendered' => $method === 'credit' ? 0 : 10000, 'change_given' => 0,
        'amount_paid' => $method === 'credit' ? 0 : 10000, 'deposit_method' => 'cash'];
};
[$c, $r1] = mhCall($m, 'POST', '/api/pos/process_sale.php', $sale($CA, $WH1, 'credit'), $tok, true);
[$c, $r2] = mhCall($m, 'POST', '/api/pos/process_sale.php', $sale($CB, $WH1, 'credit'), $tok, true);
mhCall($m, 'POST', '/api/pos/close_shift.php', ['closing_cash' => 0], $tok);
sleep(1);   // shift codes are per second
[$c, $s2] = mhCall($m, 'POST', '/api/pos/open_shift.php', ['opening_cash' => 0, 'warehouse_id' => $WH2], $tok);
[$c, $r3] = mhCall($m, 'POST', '/api/pos/process_sale.php', $sale($CD, $WH2, 'cash'), $tok, true);
ok(!empty($r1['success']) && !empty($r2['success']) && !empty($r3['success']), 'credit sales in shop one (Asha, Baraka), a cash sale in shop two (Daudi)', [$s2, $r3]);
$tp->prepare("UPDATE pos_sales SET sale_date = NOW() - INTERVAL 10 DAY WHERE sale_id = ?")->execute([(int)$r1['sale_id']]);
$tp->prepare("INSERT INTO customer_groups (group_name, group_type, status) VALUES ('P9 Group', 'manual', 'active')")->execute();
$GRP = (int)$tp->lastInsertId();
$tp->prepare('INSERT INTO customer_group_customers (group_id, customer_id) VALUES (?, ?), (?, ?)')->execute([$GRP, $CA, $GRP, $CE]);
$tp->exec("INSERT INTO marketing_campaigns (campaign_name, type, status, is_deleted) VALUES ('P9 Promo', 'sms', 'active', 0)");
$CAMP = (int)$tp->lastInsertId();
$company = (string)$tp->query("SELECT setting_value FROM system_settings WHERE setting_key = 'company_name'")->fetchColumn();
$ALL = (int)$tp->query("SELECT COUNT(*) FROM customers WHERE status <> 'deleted'")->fetchColumn();

$pv = function (array $in, string $session = 'owner') { return api(['action' => 'bulk_preview'] + $in, $session); };

section('Guards');
$r = api(['action' => 'bulk_preview', 'who' => 'all', 'body' => 'Hi'], 'viewer');
ok($r['_code'] === 403, 'without the right to send: refused (403)', $r['_raw']);
$r = api(['action' => 'bulk_preview', 'who' => 'all', 'body' => 'Hi'], 'owner', 'wrong');
ok($r['success'] !== true, 'wrong CSRF token: refused', $r['_raw']);

section('Audiences and preview');
$r = $pv(['who' => 'all', 'body' => 'Hello {customer_name}, new stock at {company_name}.']);
$p = $r['preview'] ?? [];
ok(!empty($r['success']) && $p['matched'] === $ALL && $p['skipped'] === ['no_phone' => 1, 'invalid' => 1, 'opted_out' => 1] && $p['recipients'] === $ALL - 3, 'all customers: skipped no phone 1, invalid 1, asked for no SMS 1', $r['_raw']);
ok(!isset($p['targets']), 'the browser never gets the recipient list with numbers');
ok(($p['samples'][0]['text'] ?? '') !== '' && strpos($p['samples'][0]['text'], $company . ': ') === 0 && strpos($p['samples'][0]['text'], 'Hello ') !== false && strpos($p['samples'][0]['to'], '*') !== false,
   'samples: the text exactly as sent (company name in front), numbers masked', $p['samples'] ?? []);
ok($p['price'] == 30 && abs($p['cost'] - $p['parts'] * 30) < 0.001 && $p['balance'] === 100 && $p['balance_after'] === 100 - $p['parts'] && $p['refusal'] === null, 'cost, balance and balance after', $p);
$r = $pv(['who' => 'all', 'body' => 'You owe {balance}.']);
ok($r['success'] === false && stripos($r['message'], '{balance}') !== false, '{balance} with all customers: refused (never sent with blanks)', $r['_raw']);
$r = $pv(['who' => 'owes', 'body' => 'Dear {customer_name}, you owe TSh {balance} ({days} days).']);
$p = $r['preview'] ?? [];
ok(!empty($r['success']) && $p['matched'] === 2 && $p['recipients'] === 1 && $p['skipped']['opted_out'] === 1, 'who owes: Asha and Baraka; Baraka asked for no SMS', $r['_raw']);
ok(strpos($p['samples'][0]['text'] ?? '', 'TSh 10,000 (10 days)') !== false && strpos($p['samples'][0]['text'], 'Asha Bk') !== false, 'balance and days filled per customer', $p['samples'] ?? []);
$r = $pv(['who' => 'owes', 'min_days' => '5', 'max_days' => '30', 'body' => 'x']);
ok(($r['preview']['recipients'] ?? -1) === 1, 'days owed 5-30: Asha (10 days)');
$r = $pv(['who' => 'owes', 'min_days' => '20', 'body' => 'x']);
ok(($r['preview']['recipients'] ?? -1) === 0 && stripos((string)$r['preview']['refusal'], 'Nobody') === 0, 'days owed from 20: nobody, with the reason', $r['_raw']);
$r = $pv(['who' => 'owes', 'min_days' => '9', 'max_days' => '3', 'body' => 'x']);
ok($r['success'] === false, 'days "from" above "to": refused');
$r = $pv(['who' => 'owes', 'warehouse_id' => (string)$WH2, 'body' => 'x']);
ok(($r['preview']['matched'] ?? -1) === 0, 'who owes in shop two: nobody');
$r = $pv(['who' => 'bought', 'bought_days' => '30', 'body' => 'x']);
ok(($r['preview']['matched'] ?? -1) === 3, 'bought in the last 30 days: Asha, Baraka, Daudi', $r['_raw']);
$r = $pv(['who' => 'bought', 'bought_days' => '5', 'body' => 'x']);
ok(($r['preview']['matched'] ?? -1) === 2, 'bought in the last 5 days: Baraka, Daudi (Asha bought 10 days ago)', $r['_raw']);
$r = $pv(['who' => 'bought', 'bought_days' => '30', 'warehouse_id' => (string)$WH2, 'body' => 'x']);
ok(($r['preview']['matched'] ?? -1) === 1, 'bought in shop two: Daudi only');
$r = $pv(['who' => 'all', 'warehouse_id' => (string)$WH1, 'body' => 'x']);
ok(($r['preview']['matched'] ?? -1) === 2, 'all customers of shop one: those who bought there (Asha, Baraka)');
$r = $pv(['who' => 'group', 'group_id' => (string)$GRP, 'body' => 'x']);
ok(($r['preview']['matched'] ?? -1) === 2 && ($r['preview']['recipients'] ?? -1) === 2, 'a customer group: Asha and Eliya', $r['_raw']);
$r = $pv(['who' => 'picked', 'customer_ids' => [(string)$CA, (string)$CD, (string)$CB], 'body' => 'x']);
ok(($r['preview']['matched'] ?? -1) === 3 && ($r['preview']['recipients'] ?? -1) === 2, 'hand-picked: three chosen, the one who asked for no SMS skipped');
$r = $pv(['who' => 'nobody', 'body' => 'x']);
ok($r['success'] === false, 'an unknown audience is refused');

section('A user who works in one shop');
$SCOPE_WH = $WH2;
$r = $pv(['who' => 'all', 'body' => 'x'], 'shop');
ok(($r['preview']['matched'] ?? -1) === 1, 'all customers = those who bought in the user\'s shop (Daudi)', $r['_raw']);
$r = $pv(['who' => 'owes', 'body' => 'x'], 'shop');
ok(($r['preview']['matched'] ?? -1) === 0, 'who owes: only debts of the user\'s shop (none)');
$r = $pv(['who' => 'all', 'warehouse_id' => (string)$WH1, 'body' => 'x'], 'shop');
ok($r['success'] === false && stripos($r['message'], 'shop') !== false, 'choosing another shop is refused', $r['_raw']);
$r = $pv(['who' => 'picked', 'customer_ids' => [(string)$CA, (string)$CD], 'body' => 'x'], 'shop');
ok(($r['preview']['matched'] ?? -1) === 1, 'hand-picked: a customer of another shop is left out');

section('Refusals');
$long = str_repeat('Ofa kubwa 🎉 ', 60);   // emoji: 67 characters per part → more than 10 parts
$r = $pv(['who' => 'picked', 'customer_ids' => [(string)$CA], 'body' => $long]);
ok(!empty($r['success']) && stripos((string)$r['preview']['refusal'], 'longest message') !== false, 'longer than 10 SMS: refused whole', $r['_raw']);
smsWalletUpdateAccount($TID, ['price' => 30]);
$r = $pv(['who' => 'all', 'body' => str_repeat('Offer! ', 80)]);   // 3 parts × 3 recipients = 9 ≤ 100
$need = $r['preview']['parts'] ?? 0;
ok($need > 3 && $r['preview']['refusal'] === null, 'a 3-part text to everyone fits the balance', $r['_raw']);
$bal = smsWalletBalance($TID);
$ctl->prepare("INSERT INTO sms_ledger (tenant_id, type, parts, amount, reference, note, created_by) VALUES (?, 'adjustment', ?, 0, 'P9-DRAIN', 'test', 'p9')")->execute([$TID, -($bal - 2)]);
$r = $pv(['who' => 'all', 'body' => 'Hello {customer_name}']);
ok(stripos((string)$r['preview']['refusal'], 'Not enough SMS') === 0 && stripos((string)$r['preview']['refusal'], 'short') !== false, 'not enough SMS: refused whole, saying how many are short', $r['_raw']);
$ctl->prepare("DELETE FROM sms_ledger WHERE tenant_id = ? AND reference = 'P9-DRAIN'")->execute([$TID]);
ok(smsWalletBalance($TID) === 100, 'balance restored');

section('Send now: preview = charged');
$in = ['who' => 'picked', 'customer_ids' => [(string)$CA, (string)$CD, (string)$CE], 'body' => 'Habari {customer_name}, punguzo leo kwa {company_name}!', 'campaign_id' => (string)$CAMP];
$p = ($pv($in))['preview'];
$hoursNow = smsBulkHoursOk();
$r = api(['action' => 'bulk_send', 'expect_parts' => (string)($p['parts'] + 1)] + $in);
if ($hoursNow) {
    ok($r['success'] === false && stripos($r['message'], 'changed since your preview') !== false && !$bulkRows(), 'a total different from the preview is refused, nothing queued', $r['_raw']);
    $r = api(['action' => 'bulk_send', 'expect_parts' => (string)$p['parts']] + $in);
    $rows = $bulkRows();
    ok(!empty($r['success']) && $r['queued'] === 3 && count($rows) === 3, 'sent: 3 SMS queued', $r['_raw']);
    ok(count(array_unique(array_map(fn($x) => substr($x['dedupe_key'], 0, strrpos($x['dedupe_key'], ':')), $rows))) === 1 && strpos($rows[0]['dedupe_key'], 'bulk:') === 0, 'one batch key for the three');
    ok((int)$rows[0]['context_id'] === $CAMP && $rows[0]['status'] === 'queued', 'linked to the campaign', $rows[0]);
    $asha = array_values(array_filter($rows, fn($x) => (int)$x['customer_id'] === $CA))[0] ?? [];
    ok(($asha['body'] ?? '') === 'Habari Asha Bk, punguzo leo kwa ' . $company . '!' && $asha['recipient'] === '255712000901', 'the text stored already merged, to the right number', $asha);
    $before = smsWalletBalance($TID);
    $out = asCo("include '$root/cron/sms_worker.php';", 'none');
    $charged = (int)$ctl->query("SELECT COALESCE(SUM(parts), 0) FROM sms_messages WHERE tenant_id = $TID AND event = 'bulk_sms' AND status IN ('sent','delivered')")->fetchColumn();
    ok($charged === $p['parts'] && smsWalletBalance($TID) === $before - $p['parts'], 'the worker sent them and charged exactly the previewed ' . $p['parts'] . ' SMS', [$out, $charged]);
    ok(count(array_filter($bulkRows(), fn($x) => $x['status'] === 'sent')) === 3, 'all three marked sent in the company log');
    $r = api(array_merge(['action' => 'bulk_send', 'expect_parts' => (string)$p['parts']], $in, ['campaign_id' => '999999']));
    ok($r['success'] === false && stripos($r['message'], 'campaign') !== false, 'an unknown campaign is refused', $r['_raw']);
} else {
    $r = api(['action' => 'bulk_send', 'expect_parts' => (string)$p['parts']] + $in);
    ok($r['success'] === false && stripos($r['message'], '08:00 and 20:00') !== false && !$bulkRows(), 'outside 08:00-20:00: refused, nothing queued', $r['_raw']);
}

section('Scheduled, and cancelled');
$tomorrow10 = (new DateTimeImmutable('tomorrow 10:00', new DateTimeZone('Africa/Dar_es_Salaam')))->format('Y-m-d\TH:i');
$tomorrow22 = (new DateTimeImmutable('tomorrow 22:00', new DateTimeZone('Africa/Dar_es_Salaam')))->format('Y-m-d\TH:i');
$in2 = ['who' => 'group', 'group_id' => (string)$GRP, 'body' => 'Kesho tuna ofa, {customer_name}.', 'when' => 'later'];
$p2 = ($pv($in2 + ['send_at' => $tomorrow10]))['preview'];
$r = api(['action' => 'bulk_send', 'expect_parts' => (string)$p2['parts'], 'send_at' => $tomorrow22] + $in2);
ok($r['success'] === false && stripos($r['message'], '08:00 and 20:00') !== false, 'scheduled for 22:00: refused', $r['_raw']);
$r = api(['action' => 'bulk_send', 'expect_parts' => (string)$p2['parts'], 'send_at' => date('Y-m-d\TH:i', strtotime('-2 days'))] + $in2);
ok($r['success'] === false && stripos($r['message'], 'passed') !== false, 'a time in the past: refused');
$n0 = count($bulkRows());
$r = api(['action' => 'bulk_send', 'expect_parts' => (string)$p2['parts'], 'send_at' => $tomorrow10] + $in2);
$new = array_slice($bulkRows(), $n0);
ok(!empty($r['success']) && count($new) === 2 && strtotime($new[0]['next_attempt_at']) > time() + 3600, 'scheduled for tomorrow 10:00: queued, waiting until then', [$r['_raw'], $new]);
$worker = asCo("include '$root/cron/sms_worker.php';", 'none');
ok(count(array_filter(array_slice($bulkRows(), $n0), fn($x) => $x['status'] === 'queued')) === 2, 'the worker leaves them until their time');
$batches = asCo("require_once '$root/core/sms_bulk.php'; echo json_encode(smsBulkBatches(\$pdo));");
$bj = json_decode(substr($batches, strpos($batches, '[')), true) ?: [];
$sched = array_values(array_filter($bj, fn($b) => $b['batch'] === $r['batch']))[0] ?? null;
ok($sched && (int)$sched['waiting'] === 2 && (int)$sched['total'] === 2, 'the batch is listed with 2 waiting', $batches);
$c1 = api(['action' => 'bulk_cancel', 'batch' => (string)$r['batch']]);
ok(!empty($c1['success']) && count(array_filter(array_slice($bulkRows(), $n0), fn($x) => $x['status'] === 'cancelled')) === 2, 'cancel waiting: both cancelled', $c1['_raw']);
$c2 = api(['action' => 'bulk_cancel', 'batch' => (string)$r['batch']]);
ok($c2['success'] === false, 'cancelling again: nothing left');
$c3 = api(['action' => 'bulk_cancel', 'batch' => "x' OR 1=1 --"]);
ok($c3['success'] === false, 'a made-up batch id is refused');

section('The Bulk tab');
$html = asCo("\$_SERVER['REQUEST_METHOD'] = 'GET'; \$_SERVER['HTTP_HOST'] = 'localhost'; \$_GET['tab'] = 'bulk'; ob_start(); include '$root/app/constant/communication/sms.php'; echo ob_get_clean();");
ok(strpos($html, 'id="bulkForm"') !== false && strpos($html, 'id="bk_preview"') !== false && strpos($html, 'id="bulkTable"') !== false && strpos($html, 'P9 Promo') !== false && strpos($html, 'P9 Group') !== false,
   'renders: form, preview, recent batches, campaign and group lists', substr(strip_tags($html), 0, 300));
ok(!preg_match('/(Warning:|Notice:|Deprecated:|Fatal error|Uncaught)/', $html, $wm, PREG_OFFSET_CAPTURE), 'no PHP warnings on the page', $wm ? '[' . $wm[0][0] . '] ' . substr($html, $wm[0][1], 300) : '');
ok(strpos($html, 'Shop Two') !== false, 'the shop list is there (two shops)');
