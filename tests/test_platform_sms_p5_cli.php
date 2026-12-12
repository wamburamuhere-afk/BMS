<?php
/**
 * tests/test_platform_sms_p5_cli.php — platform SMS phase 5 (sms_plan.md): the company's SMS page.
 * Event catalogue + texts (core/sms_events.php), status/preview/log (core/sms_company.php), every action of
 * api/sms/company.php run for real as a company (BMS_TENANT_ID child): guards (sign-in, permission, CSRF), preview,
 * send (to the local NextSMS stub only), opt-out, requests, settings, texts; the page's four tabs; route, permission
 * map, always-on registry, menus; the fake System Settings SMS tab gone.
 * Leaves nothing behind (company settings restored, test rows removed, control rows removed).
 *   php tests/test_platform_sms_p5_cli.php
 */
error_reporting(E_ALL & ~E_DEPRECATED);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
require_once "$root/roots.php";
require_once "$root/core/sms_company.php";

$pass = 0; $fail = 0;
function ok($c, $m, $d = '') { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m" . ($d !== '' ? "\n      -> " . substr((string)$d, 0, 600) : '') . "\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }
$CLEANUPS = [];
register_shutdown_function(function () {
    global $pass, $fail, $CLEANUPS; static $done = false; if ($done) return; $done = true;
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) { $fail++; echo "  \u{2717} the test crashed: {$err['message']}\n"; }
    foreach (array_reverse($CLEANUPS) as $fn) { try { $fn(); } catch (Throwable $e) { echo "cleanup error: {$e->getMessage()}\n"; } }
    echo "\n" . ($fail === 0 ? "ALL $pass PASSED" : "$fail FAILED, $pass passed") . "\n";
    if (function_exists('smsTestAllocationsCleanup')) smsTestAllocationsCleanup();
    exit($fail === 0 ? 0 : 1);
});
$src = fn($f) => (string)file_get_contents("$root/$f");

section('Wiring');
ok(strpos($src('roots.php'), "'sms' => COMMUNICATION_DIR . '/sms.php'") !== false, 'route sms → the SMS page');
ok(strpos($src('roots.php'), 'test_sms_config') === false && !is_file("$root/api/test_sms_config.php"), 'the fake SMS test endpoint is gone');
ok(strpos($src('core/permissions.php'), "'sms.php' => 'sms_alerts'") !== false, 'the page is guarded by sms_alerts');
$ss = $src('app/constant/settings/system_settings.php');
ok(strpos($ss, 'save_sms') === false && strpos($ss, 'id="sms"') === false && strpos($ss, 'testSmsConfig') === false, 'the fake System Settings SMS tab is gone');
ok(strpos($src('includes/settings_admin_nav.php'), "'tab' => 'sms'") === false, 'Settings list links to the SMS page, not the old tab');
$hd = $src('header.php');
ok(substr_count($hd, "getUrl('sms')") === 3, 'menu: Comms (Smart BMS), Settings and phone drawer (Smart POS)');
ok(strpos($hd, '$_sms_daily_visible = smsNavDailyVisible();') !== false && strpos($hd, '$_set_sms_visible') === false, 'Smart POS: SMS is its own menu item (core/sms_nav.php), not under Settings');
require_once "$root/core/feature_registry.php";
ok(featureForPageKey('sms_alerts') === [], 'sms_alerts is always on (no module switch hides it; the super admin switch is the gate)', json_encode(featureForPageKey('sms_alerts')));

ok(featureForPath('app/constant/communication/sms.php') === null && featureForPath('api/sms/company.php') === null, 'no module path guard blocks the page or its API');

section('Event catalogue and texts');
$cat = smsEventCatalogue();
ok(count($cat) === 8 && isset($cat['credit_reminder'], $cat['payment_received'], $cat['invoice_issued'], $cat['online_order_ready']), 'the agreed first events are there');
$okDefaults = true;
foreach ($cat as $k => $e) {
    foreach (['en', 'sw'] as $lg) {
        if (smsValidateTemplate($k, $e[$lg]) !== null) $okDefaults = false;
        if (smsSegments(smsRenderTemplate($e[$lg], array_fill_keys($e['placeholders'], str_repeat('x', 12))))['segments'] > 2) $okDefaults = false;
    }
}
ok($okDefaults, 'every default text is valid and fits in two SMS even with long values');
ok(smsValidateTemplate('credit_sale', 'Hi {customer_name} {password}') !== null, 'an unknown placeholder is refused');
ok(smsValidateTemplate('credit_sale', '   ') !== null && smsValidateTemplate('credit_sale', str_repeat('a', 460)) !== null, 'empty and too long texts are refused');
ok(smsValidateTemplate('nope', 'x') !== null, 'an unknown event is refused');
ok(smsRenderTemplate('Hi {customer_name}, owe {balance}.', ['customer_name' => 'Asha']) === 'Hi Asha, owe .', 'unfilled placeholders never reach a customer');
ok(smsReminderDaysParse('30, 7 ,7, 400, 0, 14') === [7, 14, 30], 'reminder days: unique, sorted, 1-365');

$ctl = getControlPdo();
$tenant = $ctl->query("SELECT id, db_name, company_name FROM tenants WHERE status IN ('active','trial') AND db_name <> '' AND db_name <> " . $ctl->quote(bmsCurrentDbName()) . " ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$tenant) { ok(true, 'no local company to run as (rest skipped)'); exit; }
$TID = (int)$tenant['id'];

// ── NextSMS stub, test config ───────────────────────────────────────────────
$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/bms_sms_p5_' . getmypid();
@mkdir($tmp);
$cfgFile = "$tmp/sms.php"; $stubLog = "$tmp/stub.log";
$port = 18980 + (getmypid() % 9);
file_put_contents($cfgFile, "<?php return ['token' => 'good-token-p5', 'mode' => 'test'];");
$env = getenv(); $env = is_array($env) ? $env : [];
$env['NEXTSMS_STUB_LOG'] = $stubLog;
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$root/tests/_nextsms_stub.php"], [1 => ['file', "$tmp/stub.out", 'a'], 2 => ['file', "$tmp/stub.err", 'a']], $pp, $root, $env);
for ($i = 0; $i < 200; $i++) { if (@fsockopen('127.0.0.1', $port)) break; usleep(100000); }
$CENV = $env; unset($CENV['HTTP_HOST']);
$CENV['BMS_TENANT_ID'] = (string)$TID; $CENV['BMS_SMS_CONFIG'] = $cfgFile; $CENV['BMS_NEXTSMS_BASE'] = "http://127.0.0.1:$port";
$CENV['BMS_SMS_ALERT_CAPTURE_FILE'] = "$tmp/alerts.log";
$CLEANUPS[] = function () use ($stub, $tmp) { if (is_resource($stub)) { proc_terminate($stub); proc_close($stub); } array_map('unlink', glob("$tmp/*") ?: []); @rmdir($tmp); };

/** Run PHP as the company; returns stdout+stderr. */
function asCompany(string $php): string {
    global $root, $CENV;
    $f = tempnam(sys_get_temp_dir(), 'smsp5_');
    file_put_contents($f, "<?php\nerror_reporting(E_ALL & ~E_DEPRECATED);\n" . $php);
    $p = proc_open([PHP_BINARY, $f], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $CENV);
    $o = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]); proc_close($p); @unlink($f);
    return trim($o);
}
/** Session lines: 'admin', 'viewer' (view only), 'none' (signed out). */
function sessionCode(string $who): string {
    global $UID;
    if ($who === 'none') return '';
    $admin = $who === 'admin' ? 'true' : 'false';
    $perm = $who === 'viewer' ? "['sms_alerts' => ['view' => true, 'create' => false, 'edit' => false, 'delete' => false]]"
          : ($who === 'sender' ? "['sms_alerts' => ['view' => true, 'create' => true, 'edit' => false, 'delete' => false]]"
          : ($who === 'editor' ? "['sms_alerts' => ['view' => true, 'create' => true, 'edit' => true, 'delete' => false]]" : '[]'));
    $role = $who === 'admin' ? 1 : 987654;
    return "\$_SESSION['user_id'] = $UID; \$_SESSION['role_id'] = $role; \$_SESSION['is_admin'] = $admin; \$_SESSION['user_role'] = " . ($who === 'admin' ? "'Admin'" : "'Staff'") . ";
            \$_SESSION['first_name'] = 'P5'; \$_SESSION['last_name'] = 'Tester'; \$_SESSION['user_lang'] = 'en'; \$_SESSION['permissions'] = $perm;
            \$_SESSION['scope'] = ['is_admin' => $admin, 'projects' => ['*'], 'warehouses' => ['*']];";
}
function api(array $post, string $who = 'admin', string $method = 'POST', ?string $csrf = 'tok'): array {
    global $root;
    // null = the session has its token but the request sends none (a real session always has one).
    $csrfLine = $csrf === null ? "\$_SESSION['csrf_token'] = 'tok';" : "\$_SESSION['csrf_token'] = 'tok'; \$_POST['_csrf'] = " . var_export($csrf, true) . ';';
    $out = asCompany("
        \$_SERVER['REQUEST_METHOD'] = '$method';
        require '$root/roots.php';
        " . sessionCode($who) . "
        \$_GET = \$_POST = \$_REQUEST = " . var_export($post, true) . ";
        $csrfLine
        ob_start(); \$code = 0;
        register_shutdown_function(function () { \$o = (string)ob_get_clean(); \$p = strpos(\$o, '{'); echo 'HTTP', http_response_code() ?: 200, ' ', \$p === false ? \$o : substr(\$o, \$p); });
        include '$root/api/sms/company.php';
    ");
    $code = preg_match('/HTTP(\d{3}) /', $out, $m) ? (int)$m[1] : 0;
    $j = json_decode((string)substr($out, (int)strpos($out, '{')), true);
    return ['code' => $code] + (is_array($j) ? $j : ['success' => false, 'message' => $out]);
}
function page(string $tab, string $who = 'admin'): string {
    global $root;
    return asCompany("
        \$_SERVER['REQUEST_METHOD'] = 'GET'; \$_SERVER['REQUEST_URI'] = '/sms?tab=$tab';
        require '$root/roots.php';
        " . sessionCode($who) . "
        \$_GET = ['tab' => '$tab'];
        include '$root/app/constant/communication/sms.php';
    ");
}

/** Settings → Admin → SMS Settings (Smart POS setup page). */
function setupPage(string $tab, string $who = 'admin'): string {
    global $root;
    return asCompany("
        \$_SERVER['REQUEST_METHOD'] = 'GET'; \$_SERVER['REQUEST_URI'] = '/sms_settings?tab=$tab';
        require '$root/roots.php';
        " . sessionCode($who) . "
        \$_GET = ['tab' => '$tab'];
        include '$root/app/constant/settings/sms_settings.php';
    ");
}
/** pos_simple_mode in the company database: '1' Smart POS, '0' Smart BMS. Returns the value it had (null = none). */
function setSmartPos(?string $v): ?string {
    global $root;
    $code = $v === null
        ? "\$pdo->exec(\"DELETE FROM system_settings WHERE setting_key = 'pos_simple_mode'\");"
        : "\$pdo->prepare(\"INSERT INTO system_settings (setting_key, setting_value) VALUES ('pos_simple_mode', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)\")->execute([" . var_export($v, true) . "]);";
    $out = asCompany("require '$root/roots.php'; global \$pdo;
        \$o = \$pdo->query(\"SELECT setting_value FROM system_settings WHERE setting_key = 'pos_simple_mode'\")->fetchColumn();
        $code echo json_encode(\$o === false ? null : \$o);");
    return json_decode(substr($out, (int)strrpos($out, "\n") ?: 0), true);
}
function navState(string $who = 'admin'): array {
    global $root;
    $j = json_decode(asCompany("require '$root/roots.php'; " . sessionCode($who) . " require_once '$root/core/pos_nav.php'; require_once '$root/core/sms_nav.php';
        echo json_encode(['daily' => smsNavDailyVisible(), 'setup' => smsNavSetupKey()]);"), true);
    return is_array($j) ? $j : ['daily' => null, 'setup' => null];
}

// Company facts and snapshot.
$facts = json_decode(asCompany("require '$root/roots.php'; require '$root/core/sms_schema.php'; global \$pdo; smsEnsureTenantSchema(\$pdo);
    echo json_encode(['uid' => (int)\$pdo->query('SELECT user_id FROM users WHERE role_id = 1 ORDER BY user_id LIMIT 1')->fetchColumn(),
        'settings' => \$pdo->query(\"SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'sms\\\\_%'\")->fetchAll(PDO::FETCH_KEY_PAIR),
        'max_outbox' => (int)\$pdo->query('SELECT COALESCE(MAX(id),0) FROM sms_outbox')->fetchColumn()]);"), true);
if (!is_array($facts) || !$facts['uid']) { ok(false, 'could not read the company'); exit; }
$UID = (int)$facts['uid'];
$hadAcct = $ctl->query("SELECT * FROM sms_accounts WHERE tenant_id = $TID")->fetch(PDO::FETCH_ASSOC);
$maxL = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM sms_ledger')->fetchColumn();
$maxM = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM sms_messages')->fetchColumn();
$maxR = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM sms_requests')->fetchColumn();
$maxN = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM superadmin_notifications')->fetchColumn();
$snapPS = $ctl->query("SELECT setting_key, setting_value FROM platform_settings WHERE setting_key LIKE 'sms%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$CLEANUPS[] = function () use ($ctl, $TID, $hadAcct, $maxL, $maxM, $maxR, $maxN, $snapPS, $facts, $root) {
    $keep = var_export($facts['settings'], true);
    asCompany("require '$root/roots.php'; global \$pdo;
        \$pdo->exec(\"DELETE FROM system_settings WHERE setting_key LIKE 'sms\\\\_%'\");
        \$st = \$pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?)');
        foreach ($keep as \$k => \$v) \$st->execute([\$k, \$v]);
        \$pdo->exec('DELETE FROM sms_outbox WHERE id > {$facts['max_outbox']}');
        \$pdo->exec(\"DELETE FROM customers WHERE notes = 'SMSP5-TEST'\");
        \$pdo->exec(\"DELETE FROM activity_logs WHERE user_id = {$facts['uid']} AND (action LIKE '%SMS%') AND created_at > NOW() - INTERVAL 1 HOUR\");");
    $ctl->exec("DELETE FROM sms_ledger WHERE id > $maxL");
    $ctl->exec("DELETE FROM sms_messages WHERE id > $maxM");
    $ctl->exec("DELETE FROM sms_requests WHERE id > $maxR");
    $ctl->exec("DELETE FROM superadmin_notifications WHERE id > $maxN");
    if ($hadAcct) {
        $ctl->prepare('UPDATE sms_accounts SET enabled = ?, sender_name = ?, price = ?, low_threshold = ?, essential_fallback = ? WHERE tenant_id = ?')
            ->execute([$hadAcct['enabled'], $hadAcct['sender_name'], $hadAcct['price'], $hadAcct['low_threshold'], $hadAcct['essential_fallback'], $TID]);
    } else {
        $ctl->exec("DELETE FROM sms_accounts WHERE tenant_id = $TID");
    }
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key LIKE 'sms%'");
    $st = $ctl->prepare('INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?)');
    foreach ($snapPS as $k => $v) $st->execute([$k, $v]);
};
// Test customers (one opted out).
$cust = json_decode(asCompany("require '$root/roots.php'; global \$pdo;
    \$pdo->exec(\"INSERT INTO customers (customer_name, phone, status, notes) VALUES ('SMSP5 Asha', '0712000551', 'active', 'SMSP5-TEST')\"); \$a = (int)\$pdo->lastInsertId();
    \$pdo->exec(\"INSERT INTO customers (customer_name, phone, status, notes, sms_opt_out) VALUES ('SMSP5 Baraka', '0712000552', 'active', 'SMSP5-TEST', 1)\"); \$b = (int)\$pdo->lastInsertId();
    echo json_encode([\$a, \$b]);"), true);
[$CA, $CB] = is_array($cust) ? $cust : [0, 0];
ok($CA > 0 && $CB > 0, 'test customers created');

section('Guards');
$r = api(['action' => 'preview', 'body' => 'x'], 'none');
ok($r['code'] === 401 && !$r['success'], 'signed out → 401', json_encode($r));
$r = api(['action' => 'preview', 'body' => 'x'], 'admin', 'POST', 'wrong');
ok($r['code'] === 419 && !$r['success'], 'wrong CSRF token → 419', json_encode($r));
$r = api(['action' => 'preview', 'body' => 'x'], 'admin', 'POST', null);
ok($r['code'] === 419, 'no CSRF token → 419', json_encode($r));
$r = api(['action' => 'nope'], 'admin');
ok($r['code'] === 400, 'unknown action → 400');
$r = api(['action' => 'preview', 'body' => 'x'], 'admin', 'PUT');
ok($r['code'] === 405, 'other methods → 405');
$r = api(['action' => 'send', 'to' => '0712000551', 'body' => 'hi'], 'viewer');
ok($r['code'] === 403, 'view-only user cannot send', json_encode($r));
$r = api(['action' => 'save_settings', 'lang' => 'sw'], 'sender');
ok($r['code'] === 403, 'a sender cannot change settings', json_encode($r));
foreach (['request_topup', 'request_sender', 'cancel_request', 'save_template', 'reset_template', 'set_opt_out'] as $a) {
    $r = api(['action' => $a], 'viewer');
    if ($r['code'] !== 403) { ok(false, "view-only user refused $a", json_encode($r)); break; }
}
ok(true, 'view-only user is refused every change');

section('Not switched on yet');
$ctl->exec("DELETE FROM sms_accounts WHERE tenant_id = $TID");
$o = page('overview');
ok(strpos($o, 'not switched on for your company yet') !== false, 'the page explains SMS are not on yet', substr(strip_tags($o), 0, 300));
$r = api(['action' => 'send', 'to' => '0712000551', 'body' => 'hello'], 'admin');
ok(!$r['success'] && $r['code'] === 422, 'sending is refused', json_encode($r));

section('Switched on, with SMS');
$ctl->prepare("INSERT INTO platform_settings (setting_key, setting_value) VALUES ('sms_provider_balance', '1000000') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()")->execute();
require_once __DIR__ . '/_sms_alloc_helper.php'; smsTestAllocate(1000);
smsWalletSetEnabled($TID, true);
smsWalletUpdateAccount($TID, ['sender_name' => null, 'price' => 30]);
$g = smsWalletGive($TID, 50, 'P5TEST-' . getmypid(), 'p5 test', 'p5 test');
ok($g['ok'] ?? false, 'the company has 50 SMS', json_encode($g));
$prefix = $tenant['company_name'] . ': ';

$r = api(['action' => 'preview', 'body' => 'Habari']);
ok($r['success'] && $r['text'] === $prefix . 'Habari' && $r['parts'] === 1 && abs($r['cost'] - 30) < 0.001, 'preview shows the company prefix, parts and cost', json_encode($r));
$long = str_repeat('a', 160 - mb_strlen($prefix) + 1);
$r = api(['action' => 'preview', 'body' => $long]);
ok($r['parts'] === 2, 'the prefix is counted: a body that alone fits one SMS becomes two', json_encode($r));
$r = api(['action' => 'preview', 'body' => 'Habari 😀']);
ok($r['unicode'] === true, 'emoji are flagged (fewer letters per SMS)');
$r = api(['action' => 'preview', 'body' => str_repeat('a', 1600)]);
ok($r['too_long'] === true, 'more than 10 SMS is flagged');

$r = api(['action' => 'send', 'to' => 'abc', 'body' => 'hi']);
ok(!$r['success'] && strpos($r['message'], 'valid') !== false, 'an invalid number is refused');
$r = api(['action' => 'send', 'to' => '0712000551', 'body' => '  ']);
ok(!$r['success'], 'an empty message is refused');
$r = api(['action' => 'send', 'customer_id' => (string)$CB, 'body' => 'hi']);
ok(!$r['success'] && strpos($r['message'], 'asked not to receive') !== false, 'an opted-out customer is refused', json_encode($r));
$r = api(['action' => 'send', 'customer_id' => '999999999', 'body' => 'hi']);
ok(!$r['success'] && strpos($r['message'], 'not found') !== false, 'an unknown customer is refused');
$r = api(['action' => 'send', 'to' => '0712000551', 'body' => str_repeat('a', 1600)]);
ok(!$r['success'] && strpos($r['message'], 'too long') !== false, 'a message over 10 SMS is refused');

$tag = 'P5 hello ' . getmypid();
$r = api(['action' => 'send', 'customer_id' => (string)$CA, 'body' => $tag], 'sender');
ok($r['success'] && $r['parts'] === 1 && $r['balance'] === 49, 'a user with the send right sends to a customer (number taken from the customer); 1 SMS paid', json_encode($r));
$row = json_decode(asCompany("require '$root/roots.php'; global \$pdo; echo json_encode(\$pdo->query(\"SELECT * FROM sms_outbox WHERE body = " . var_export($tag, true) . "\")->fetchAll(PDO::FETCH_ASSOC));"), true);
ok(is_array($row) && count($row) === 1 && $row[0]['status'] === 'sent' && $row[0]['recipient'] === '255712000551' && (int)$row[0]['customer_id'] === $CA && $row[0]['context_type'] === 'manual' && (int)$row[0]['created_by'] === $UID,
   'recorded once in the company log: sent, normalised number, customer, sender', json_encode($row));
$stubSent = (string)@file_get_contents($stubLog);
ok(strpos($stubSent, $prefix . $tag) !== false || strpos($stubSent, json_encode($prefix . $tag)) !== false || strpos(json_encode($stubSent), trim(json_encode($prefix . $tag), '"')) !== false, 'NextSMS (stub) got the text with the company prefix');
$r = api(['action' => 'send', 'customer_id' => (string)$CA, 'body' => $tag], 'sender');
ok(!$r['success'] && strpos($r['message'], 'already sent') !== false, 'a double click sends once', json_encode($r));

section('Opt-out');
$r = api(['action' => 'set_opt_out', 'customer_id' => (string)$CA, 'opt_out' => '1']);
ok($r['success'], 'a customer is put on the no-SMS list');
$r = api(['action' => 'send', 'customer_id' => (string)$CA, 'body' => 'again ' . getmypid()]);
ok(!$r['success'] && strpos($r['message'], 'asked not to receive') !== false, 'and is then refused');
$r = api(['action' => 'set_opt_out', 'customer_id' => (string)$CA, 'opt_out' => '0']);
ok($r['success'], 'and can be taken off the list');
$r = api(['action' => 'set_opt_out', 'customer_id' => '999999999', 'opt_out' => '1']);
ok(!$r['success'], 'an unknown customer cannot be listed');
$r = api(['action' => 'search_customers', 'q' => 'SMSP5'], 'admin', 'GET');
$names = array_column($r['results'] ?? [], 'opt_out', 'id');
ok(isset($names[$CA], $names[$CB]) && $names[$CB] === true && $names[$CA] === false, 'customer search returns phone and the no-SMS flag', json_encode($r));

section('Requests to the provider');
$r = api(['action' => 'request_topup', 'quantity' => 'ten']);
ok(!$r['success'], 'a quantity must be a whole number');
$r = api(['action' => 'request_topup', 'quantity' => '500', 'note' => 'paid M-Pesa']);
ok($r['success'], 'a top-up request is sent', json_encode($r));
$req = $ctl->query("SELECT * FROM sms_requests WHERE id > $maxR AND tenant_id = $TID ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
ok(count($req) === 1 && $req[0]['request_type'] === 'topup' && (int)$req[0]['quantity'] === 500 && $req[0]['status'] === 'pending', 'recorded for the super admin');
ok((int)$ctl->query("SELECT COUNT(*) FROM superadmin_notifications WHERE id > $maxN AND type = 'sms_request'")->fetchColumn() === 1, 'the super admin bell rings');
$r = api(['action' => 'request_topup', 'quantity' => '100']);
ok(!$r['success'], 'one waiting top-up request at a time');
$r = api(['action' => 'request_sender', 'sender_name' => 'A']);
ok(!$r['success'], 'a sender name must be 3-11 letters');
$r = api(['action' => 'request_sender', 'sender_name' => 'RELIVER']);
ok($r['success'], 'a sender name request is sent');
$o = setupPage('account');
ok(strpos($o, 'Your requests') !== false && strpos($o, 'RELIVER') !== false && strpos($o, 'js-cancel') !== false, 'the page lists the waiting requests with Withdraw');
$r = api(['action' => 'cancel_request', 'request_id' => (string)$req[0]['id']]);
ok($r['success'] && $ctl->query("SELECT status FROM sms_requests WHERE id = {$req[0]['id']}")->fetchColumn() === 'cancelled', 'a waiting request can be withdrawn');
$r = api(['action' => 'cancel_request', 'request_id' => (string)$req[0]['id']]);
ok(!$r['success'], 'not twice');
$other = (int)$ctl->query("SELECT id FROM sms_requests WHERE tenant_id <> $TID AND status = 'pending' LIMIT 1")->fetchColumn();
if ($other) { $r = api(['action' => 'cancel_request', 'request_id' => (string)$other]); ok(!$r['success'], "another company's request cannot be withdrawn"); }
else {
    $ctl->exec("INSERT INTO sms_requests (tenant_id, request_type, quantity, status, created_at) VALUES (" . ($TID + 100000) . ", 'topup', 5, 'pending', NOW())");
    $fid = (int)$ctl->lastInsertId();
    $r = api(['action' => 'cancel_request', 'request_id' => (string)$fid]);
    ok(!$r['success'] && $ctl->query("SELECT status FROM sms_requests WHERE id = $fid")->fetchColumn() === 'pending', "another company's request cannot be withdrawn");
}

section('Settings and texts');
$r = api(['action' => 'save_settings', 'events' => ['credit_reminder', 'payment_received', 'bogus'], 'staff_alerts' => '1', 'lang' => 'en', 'reminder_days' => '14, 7, 30']);
ok($r['success'], 'settings saved', json_encode($r));
$set = json_decode(asCompany("require '$root/roots.php'; require '$root/core/sms_wallet.php'; require '$root/core/sms_events.php'; global \$pdo;
    echo json_encode(['cr' => smsEventEnabled('credit_reminder'), 'pr' => smsEventEnabled('payment_received'), 'cs' => smsEventEnabled('credit_sale'), 'staff' => smsEventEnabled('notif:x'),
        'bogus' => smsSettingFresh(\$pdo, 'sms_event_bogus'), 'lang' => smsCompanyLang(\$pdo), 'days' => smsReminderDays(\$pdo)]);"), true);
ok($set['cr'] && $set['pr'] && !$set['cs'] && $set['staff'], 'the switches the sending side reads follow the page');
ok($set['bogus'] === null, 'an unknown event is never stored');
ok($set['lang'] === 'en' && $set['days'] === [7, 14, 30], 'language and reminder days stored');
$r = api(['action' => 'save_settings', 'lang' => 'fr', 'reminder_days' => '7']);
ok(!$r['success'], 'an unknown language is refused');
$r = api(['action' => 'save_settings', 'lang' => 'sw', 'reminder_days' => '0, 400']);
ok(!$r['success'], 'reminder days outside 1-365 are refused');
$r = api(['action' => 'save_settings', 'lang' => 'sw', 'reminder_days' => 'abc']);
ok(!$r['success'], 'reminder days must be numbers');
$after = json_decode(asCompany("require '$root/roots.php'; require '$root/core/sms_wallet.php'; require '$root/core/sms_events.php'; global \$pdo;
    echo json_encode(['cr' => smsEventEnabled('credit_reminder'), 'lang' => smsCompanyLang(\$pdo)]);"), true);
ok(($after['cr'] ?? false) === true && ($after['lang'] ?? '') === 'en', 'a refused save changes nothing', json_encode($after));
$r = api(['action' => 'save_template', 'event' => 'payment_received', 'lang' => 'sw', 'text' => 'Asante {customer_name}, TSh {amount} imepokelewa.']);
ok($r['success'], 'a company text is saved');
$r = api(['action' => 'save_template', 'event' => 'payment_received', 'lang' => 'sw', 'text' => 'Siri {password}']);
ok(!$r['success'] && strpos($r['message'], 'placeholder') !== false, 'an unknown placeholder is refused');
$r = api(['action' => 'save_template', 'event' => 'nope', 'lang' => 'sw', 'text' => 'x']);
ok(!$r['success'], 'an unknown event is refused');
$tpl = asCompany("require '$root/roots.php'; require '$root/core/sms_events.php'; global \$pdo; echo smsEventTemplate(\$pdo, 'payment_received', 'sw');");
ok($tpl === 'Asante {customer_name}, TSh {amount} imepokelewa.', 'the sending side uses the company text');
$r = api(['action' => 'reset_template', 'event' => 'payment_received', 'lang' => 'sw']);
ok($r['success'] && $r['text'] === $cat['payment_received']['sw'], 'the standard text can be brought back');

section('The page');
$o = page('overview');
ok(strpos($o, 'id="smsBalance"') !== false && strpos($o, '>49<') !== false, 'Overview shows the balance (49)', '');
ok(strpos($o, 'Test mode') !== false, 'Overview says test mode');
ok(strpos($o, $prefix) !== false && strpos($o, 'Those letters are counted') !== false, 'Overview explains the company prefix');
$o = page('send');
ok(strpos($o, 'id="sendForm"') !== false && strpos($o, 'id="sn_customer"') !== false && strpos($o, 'id="sn_preview"') !== false, 'Send tab: form, customer search, preview');
$o = page('messages');
ok(strpos($o, 'id="smsLogTable"') !== false && strpos($o, htmlspecialchars($tag)) !== false, 'the old Messages tab link opens the daily page, which lists the sent message');
// Smart BMS too (2026-12-12): setup is only in Settings → Admin → SMS Settings; the daily page has no Settings tab.
$o = page('overview');
ok(strpos($o, 'id="smsGoSettings"') !== false && strpos($o, 'tab=settings') === false && strpos($o, 'id="topupForm"') === false, 'Smart BMS daily page: a Settings button for the admin, no Settings tab, no requests');
$o = page('settings');
ok(strpos($o, 'id="settingsForm"') === false && strpos($o, 'id="smsBalance"') === false, 'old sms?tab=settings link: the admin is sent on to SMS Settings', substr(strip_tags($o), 0, 200));
$o = setupPage('account');
ok(strpos($o, 'id="topupForm"') !== false && strpos($o, 'id="senderForm"') !== false && strpos($o, 'id="smsGoSend"') !== false, 'Smart BMS SMS Settings: requests, and a Send SMS button back to daily SMS');
ok(strpos($o, 'data-sa-key="sms_settings"') !== false && strpos($o, 'id="sendForm"') === false, 'it sits in the Settings → Admin list; no sending there');
ok(strpos($o, 'id="settingsForm"') !== false && strpos($o, 'id="sms-automatic"') !== false && strpos($o, 'nav-tabs') === false, 'one SMS Settings page, no tabs: sender name & SMS, then automatic messages (like the LMS)');
$o = page('overview');
ok(strpos($o, 'id="smsGoOne"') !== false && strpos($o, 'id="smsGoBulk"') !== false && strpos($o, 'id="smsLogTable"') !== false && strpos($o, 'nav-tabs') === false,
   'daily page, no tabs: Send to one customer and Send bulk SMS buttons above the messages sent (like the LMS)');
$o = page('overview', 'viewer');
ok(strpos($o, 'id="smsGoSettings"') === false && strpos($o, 'id="smsGoOne"') === false && strpos($o, 'id="smsLogTable"') !== false, 'a view-only user sees the messages sent, but no SMS Settings or send buttons');
$o = setupPage('settings');
ok(strpos($o, 'id="settingsForm"') !== false && strpos($o, 'ev_credit_reminder') !== false && strpos($o, 'tpl_credit_reminder_sw') !== false && strpos($o, 'oo_customer') !== false,
   'SMS Settings: switches, texts EN/SW, no-SMS list');
ok(preg_match('/id="ev_credit_reminder"[^>]*checked/', $o) === 1 && preg_match('/id="ev_credit_sale"[^>]*checked/', $o) === 0, 'switches show what is saved');
ok(strpos($o, 'ev_sale_receipt') === false, 'the receipt is never an automatic switch');
$o = page('settings', 'viewer');
ok(strpos($o, 'id="settingsForm"') === false && strpos($o, 'tab=settings') === false, 'a view-only user gets no Settings tab');
$o = page('send', 'viewer');
ok(strpos($o, 'id="sendForm"') === false, 'a view-only user gets no Send tab');
$o = page('overview', 'viewer');
ok(strpos($o, 'id="topupForm"') === false, 'a view-only user cannot ask for SMS');
$o = page('overview', 'none');
ok(strpos($o, 'smsBalance') === false, 'signed out: nothing is shown');
$o = page('<script>');
ok(strpos($o, '<script>"') === false && strpos($o, 'id="smsBalance"') !== false, 'an unknown tab falls back to Overview');

section('Smart POS: daily SMS menu item, setup only in Settings → Admin (same split as Smart BMS above)');
$nb = navState();
ok($nb['daily'] === false && $nb['setup'] === 'sms_settings', 'Smart BMS: no Smart POS SMS item; Settings → Admin opens SMS Settings', json_encode($nb));
ok(strpos(setupPage('settings', 'editor'), 'id="settingsForm"') === false, 'Smart BMS: SMS Settings is for an admin only, even with the edit right');
$r = api(['action' => 'save_settings', 'lang' => 'sw', 'reminder_days' => '7'], 'editor');
ok($r['code'] === 403, 'Smart BMS: the setup actions refuse a non-admin', json_encode($r));
$posWas = setSmartPos('1');
$CLEANUPS[] = function () use ($posWas) { setSmartPos($posWas); };
$n = navState();
ok($n['daily'] === true && $n['setup'] === 'sms_settings', 'Smart POS, SMS switched on: the SMS menu item shows; Settings → Admin opens SMS Settings', json_encode($n));
ok(navState('viewer')['daily'] === true && navState('none')['daily'] === false, 'a role given the SMS view right sees it too; signed out does not');
smsWalletSetEnabled($TID, false);
ok(navState()['daily'] === false, 'SMS not switched on by the super admin: no SMS menu item');
smsWalletSetEnabled($TID, true);
$o = page('overview');
ok(preg_match('#class="nav-link" href="[^"]*/sms"><i class="bi bi-chat-dots"></i> SMS</a>#', $o) === 1, 'the header has the SMS item (after Subscription)', '');
ok(preg_match('#class="dropdown-item" href="[^"]*/sms"#', $o) === 0, 'and SMS is no longer in the Settings dropdown');
ok(strpos($o, 'id="smsBalance"') !== false && strpos($o, 'progress-bar') !== false && strpos($o, 'Messages come from') !== false, 'daily Overview: SMS left with a bar, and the sender name');
ok(strpos($o, 'id="topupForm"') === false && strpos($o, 'id="senderForm"') === false && strpos($o, 'tab=settings') === false, 'no requests and no Settings tab on the daily page');
ok(strpos($o, 'sms_settings') !== false, 'the admin gets a link to SMS Settings');
ok(strpos(page('settings'), 'id="settingsForm"') === false, '?tab=settings on the daily page falls back to Overview');
// (the test user id is a real admin, and header.php re-reads the role, so only the setup form is checked here)
ok(strpos(page('settings', 'editor'), 'id="settingsForm"') === false && strpos(page('overview', 'editor'), 'id="topupForm"') === false, 'a role with the edit right still gets no setup on the daily page in Smart POS');
$o = setupPage('account');
ok(strpos($o, 'id="topupForm"') !== false && strpos($o, 'id="senderForm"') !== false && strpos($o, 'SMS Settings') !== false, 'SMS Settings: get more SMS and the sender name', '');
ok(strpos($o, 'data-sa-key="sms_settings"') !== false && strpos($o, 'id="sendForm"') === false, 'it sits in the Settings → Admin list; no sending there');
$o = setupPage('settings');
ok(strpos($o, 'id="settingsForm"') !== false && strpos($o, 'tpl_credit_reminder_sw') !== false && strpos($o, 'oo_customer') !== false, 'SMS Settings: automatic messages, texts, no-SMS list');
ok(strpos(setupPage('settings', 'editor'), 'id="settingsForm"') === false, 'not for anyone but an admin, even with the edit right');
$r = api(['action' => 'save_settings', 'lang' => 'sw', 'reminder_days' => '7'], 'editor');
ok($r['code'] === 403, 'the setup actions refuse a non-admin in Smart POS', json_encode($r));

section('Smart POS: credit reminder, receipt, Messaging & Reminders');
$render = function (string $uri, array $get, string $file) use ($root) {
    return asCompany("\$_SERVER['REQUEST_METHOD'] = 'GET'; \$_SERVER['REQUEST_URI'] = " . var_export($uri, true) . ";
        require '$root/roots.php'; " . sessionCode('admin') . " \$_GET = " . var_export($get, true) . "; include '$root/$file';");
};
// The value passed to PosCreditAging.init (CLI has no HTTP_HOST, so buildUrl may print a notice before it).
$smsCfg = function (string $html): string { $i = strpos($html, 'smsReminder: '); $j = $i === false ? false : strpos($html, 'filters:', $i); return $i === false || $j === false ? '' : substr($html, $i, $j - $i); };
$cc = $render('/credit-customers', [], 'app/bms/pos/pos_credit_customers.php');
ok(preg_match('#\{"url":"[^"]*credit_reminder\.php","csrf":"[^"]+"\}#', $smsCfg($cc)) === 1 && strpos($cc, 'Send SMS reminder') !== false, 'Credit customers: each row offers "Send SMS reminder"', $smsCfg($cc));
$saleId = (int)trim(asCompany("require '$root/roots.php'; global \$pdo; echo (int)\$pdo->query('SELECT sale_id FROM pos_sales ORDER BY sale_id DESC LIMIT 1')->fetchColumn();"));
if ($saleId > 0) {
    $rc = $render('/print_receipt?id=' . $saleId, ['id' => (string)$saleId], 'api/pos/print_receipt.php');
    ok(strpos($rc, 'id="smsReceiptForm"') !== false && strpos($rc, 'smsReceiptOpen()') !== false && strpos($rc, 'Send this receipt by SMS to which phone number') === false, 'the receipt has "Send by SMS" as a small form, no pop-up', substr($rc, 0, 300));
}
$mods = json_decode(asCompany("require '$root/roots.php'; " . sessionCode('admin') . " require_once '$root/core/module_requests.php';
    echo json_encode(['keys' => array_column(listAvailableModulesForTenant(bmsCurrentTenantId()), 'key'), 'hidden' => moduleHiddenForProduct('communication'),
                      'req' => createModuleRequest((int)bmsCurrentTenantId(), 'communication', 1, 'p5 test')]);"), true);
ok(is_array($mods) && !in_array('communication', $mods['keys'], true) && $mods['hidden'] === true && in_array('sales', $mods['keys'], true), 'Available Modules: Messaging & Reminders is not offered to Smart POS', json_encode($mods));
ok(is_array($mods) && $mods['req']['ok'] === false && stripos((string)$mods['req']['error'], 'Smart POS') !== false, 'and cannot be requested');
smsWalletSetEnabled($TID, false);
$cc = $render('/credit-customers', [], 'app/bms/pos/pos_credit_customers.php');
ok(strpos($smsCfg($cc), 'null') !== false && strpos($smsCfg($cc), 'credit_reminder') === false, 'SMS not switched on: no SMS reminder on credit customers', $smsCfg($cc));
if ($saleId > 0) ok(strpos($render('/print_receipt?id=' . $saleId, ['id' => (string)$saleId], 'api/pos/print_receipt.php'), 'id="smsReceiptForm"') === false, 'and no "Send by SMS" on the receipt');
smsWalletSetEnabled($TID, true);
setSmartPos($posWas);
ok(strpos(setupPage('settings'), 'id="settingsForm"') !== false, 'Smart BMS: SMS Settings holds the setup (no longer sent back to the SMS page)');
$mods = json_decode(asCompany("require '$root/roots.php'; " . sessionCode('admin') . " require_once '$root/core/module_requests.php';
    echo json_encode(array_column(listAvailableModulesForTenant(bmsCurrentTenantId()), 'description', 'key'));"), true);
ok(is_array($mods) && isset($mods['communication']) && stripos($mods['communication'], 'SMS') === false, 'Smart BMS still offers Messaging & Reminders, described without SMS', json_encode($mods['communication'] ?? null));


section('Company log scope');
$log = json_decode(asCompany("require '$root/roots.php'; require '$root/core/sms_company.php'; " . sessionCode('sender') . " global \$pdo;
    \$pdo->exec(\"INSERT INTO sms_outbox (recipient, body, status, context_type, created_by, warehouse_id) VALUES ('255712000553', 'P5 other user', 'sent', 'manual', 1, NULL)\");
    \$mine = smsCompanyLog(\$pdo, ['from' => date('Y-m-d'), 'to' => date('Y-m-d')]);
    \$_SESSION['scope']['is_admin'] = true; \$_SESSION['is_admin'] = true; \$_SESSION['role_id'] = 1;
    \$all = smsCompanyLog(\$pdo, ['from' => date('Y-m-d'), 'to' => date('Y-m-d')]);
    echo json_encode(['mine' => array_column(\$mine, 'body'), 'all' => array_column(\$all, 'body')]);"), true);
ok(is_array($log) && in_array($tag, $log['mine'], true) && !in_array('P5 other user', $log['mine'], true), 'a user who is not an admin sees their own messages, not company-wide ones by others', json_encode($log));
ok(is_array($log) && in_array('P5 other user', $log['all'], true), 'an admin sees every message');
$f = json_decode(asCompany("require '$root/roots.php'; require '$root/core/sms_company.php'; " . sessionCode('admin') . " global \$pdo;
    echo json_encode([count(smsCompanyLog(\$pdo, ['status' => 'failed', 'q' => " . var_export($tag, true) . "])), count(smsCompanyLog(\$pdo, ['q' => " . var_export($tag, true) . "])), count(smsCompanyLog(\$pdo, ['status' => \"x' OR 1=1 --\"]))]);"), true);
ok($f[0] === 0 && $f[1] === 1 && $f[2] >= 1, 'filters by status and text; a bad status is ignored, never put into SQL', json_encode($f));

section('Control side');
ok(smsWalletBalance($TID) === 49, 'the balance changed only by the one sent SMS');
ok((int)$ctl->query("SELECT COUNT(*) FROM sms_ledger WHERE id > $maxL AND tenant_id = $TID AND type NOT IN ('credit','charge','hold','release')")->fetchColumn() === 0, 'the page wrote nothing else to the ledger');
