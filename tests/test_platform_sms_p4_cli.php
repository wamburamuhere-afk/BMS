<?php
/**
 * tests/test_platform_sms_p4_cli.php — platform SMS phase 4 (sms_plan.md B2): SMS bundles sold on BJP invoices.
 * A BJP service marked "SMS per unit"; a FULLY paid invoice gives quantity × that to the linked company, once,
 * against the invoice number. Part payment → nothing. Price below cost + margin, no NextSMS stock, customer not
 * linked → alert, nothing given (stock shortage retried). Voided payment → alert only. Real endpoints:
 * create_nip_product, update_nip_product, get_service_price_terms, save_invoice, record_payment, void_payment.
 * Everything is 'SMSB-TEST' / 'smsbtest*' and removed afterwards.
 *   php tests/test_platform_sms_p4_cli.php
 */
error_reporting(E_ALL & ~E_DEPRECATED);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
$_SERVER['HTTP_HOST'] = 'localhost';
require_once "$root/roots.php";

$pass = 0; $fail = 0;
function ok($c, $m, $d = '') { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m" . ($d !== '' ? "\n      -> " . substr((string)$d, 0, 500) : '') . "\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }
register_shutdown_function(function () {
    global $pass, $fail; static $done = false; if ($done) return; $done = true;
    foreach (array_reverse($GLOBALS['TEST_CLEANUPS'] ?? []) as $fn) { try { $fn(); } catch (Throwable $e) { echo "cleanup error: {$e->getMessage()}\n"; } }
    echo "\n" . ($fail === 0 ? "ALL $pass PASSED" : "$fail FAILED, $pass passed") . "\n";
    if (function_exists('smsTestAllocationsCleanup')) smsTestAllocationsCleanup();
    exit($fail === 0 ? 0 : 1);
});

section('Wiring');
$src = fn($f) => file_get_contents("$root/$f");
ok(strpos($src('core/vendor_bridge.php'), 'vsbInvoiceLines(') !== false && strpos($src('core/vendor_bridge.php'), 'vbSmsPaymentVoided(') !== false, 'the paid-invoice bridge handles SMS bundles and voided payments');
ok(strpos($src('includes/service_type_switches.php'), 'sms_bundle_parts') !== false && strpos($src('includes/service_type_switches.php'), '$isVendor') !== false, 'the service form has the SMS-per-unit field, on BJP\'s install only');

global $pdo;
require_once "$root/core/vendor_bridge.php";
require_once "$root/core/payment_source.php";
require_once "$root/core/sms_schema.php";
require_once "$root/core/sms_wallet.php";
sptEnsureSchema($pdo);
ob_start(); sptEnsureLineColumns($pdo); ob_end_clean();
smsEnsureTenantSchema($pdo);
vbEnsureOutbox($pdo);
$c = getControlPdo();

$uid  = (int)$pdo->query("SELECT user_id FROM users WHERE role_id = 1 ORDER BY user_id LIMIT 1")->fetchColumn();
$wid  = (int)$pdo->query("SELECT warehouse_id FROM warehouses WHERE status = 'active' ORDER BY warehouse_id LIMIT 1")->fetchColumn();
$bank = (int)(cashBankAccounts($pdo)[0]['account_id'] ?? 0);
if (!$uid || !$wid || !$bank || !vlLinkReady() || !vbAlertsReady()) { ok(false, 'needs an admin, a warehouse, a bank account and an upgraded control DB'); exit; }

$snapPS = $c->query("SELECT setting_key, setting_value FROM platform_settings WHERE setting_key LIKE 'sms%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$cleanup = function () use ($pdo, $c, $snapPS) {
    $in = fn($a) => $a ? implode(',', array_map('intval', $a)) : '0';
    $invIds = $pdo->query("SELECT invoice_id FROM invoices WHERE notes = 'SMSB-TEST'")->fetchAll(PDO::FETCH_COLUMN);
    $inv = $in($invIds);
    $refs = $pdo->query("SELECT invoice_number FROM invoices WHERE invoice_id IN ($inv)")->fetchAll(PDO::FETCH_COLUMN);
    if ($refs) $c->exec("DELETE FROM vendor_bridge_alerts WHERE invoice_ref IN (" . implode(',', array_map([$c, 'quote'], $refs)) . ")");
    $pay = $in($pdo->query("SELECT DISTINCT p.payment_id FROM payments p LEFT JOIN payment_allocations pa ON pa.payment_id = p.payment_id
                             WHERE p.invoice_id IN ($inv) OR (pa.target_type = 'invoice' AND pa.target_id IN ($inv))")->fetchAll(PDO::FETCH_COLUMN));
    $nums = $pdo->query("SELECT payment_number FROM payments WHERE payment_id IN ($pay)")->fetchAll(PDO::FETCH_COLUMN);
    if ($nums) $pdo->exec("DELETE FROM bank_transactions WHERE reference_number IN (" . implode(',', array_map([$pdo, 'quote'], $nums)) . ")");
    $pdo->exec("DELETE FROM bank_transactions WHERE reference_number = 'SMSB-TEST'");
    $pdo->exec("DELETE jei FROM journal_entry_items jei JOIN journal_entries je ON je.entry_id = jei.entry_id
                 WHERE (je.entity_type IN ('payment','payment_void') AND je.entity_id IN ($pay))
                    OR (je.entity_type IN ('invoice','invoice_cogs','invoice_void') AND je.entity_id IN ($inv))");
    $pdo->exec("DELETE FROM journal_entries WHERE (entity_type IN ('payment','payment_void') AND entity_id IN ($pay))
                    OR (entity_type IN ('invoice','invoice_cogs','invoice_void') AND entity_id IN ($inv))");
    $pdo->exec("DELETE FROM payment_allocations WHERE payment_id IN ($pay)");
    $pdo->exec("DELETE FROM payments WHERE payment_id IN ($pay)");
    $pdo->exec("DELETE FROM vendor_bridge_outbox WHERE invoice_id IN ($inv)");
    $pdo->exec("DELETE FROM invoice_items WHERE invoice_id IN ($inv)");
    try { $pdo->exec("DELETE FROM workflow_signatures WHERE entity_type = 'invoice' AND entity_id IN ($inv)"); } catch (Throwable $e) {}
    try { $pdo->exec("DELETE FROM subscription_contracts WHERE invoice_id IN ($inv)"); } catch (Throwable $e) {}
    $pdo->exec("DELETE FROM invoices WHERE invoice_id IN ($inv)");
    $p = $in($pdo->query("SELECT product_id FROM products WHERE product_name LIKE 'SMSB-TEST%'")->fetchAll(PDO::FETCH_COLUMN));
    foreach (['service_price_terms', 'vendor_subscription_services', 'vendor_sms_bundles', 'products'] as $tb) $pdo->exec("DELETE FROM $tb WHERE product_id IN ($p)");
    foreach ($pdo->query("SELECT customer_id, ledger_account_id FROM customers WHERE customer_name LIKE 'SMSB-TEST%'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['ledger_account_id']) $pdo->exec("DELETE FROM accounts WHERE account_id = " . (int)$r['ledger_account_id']);
        $pdo->exec("DELETE FROM customers WHERE customer_id = " . (int)$r['customer_id']);
    }
    $ti = $in($c->query("SELECT id FROM tenants WHERE subdomain LIKE 'smsbtest%'")->fetchAll(PDO::FETCH_COLUMN));
    foreach (['tenant_payments', 'tenant_admin_log', 'vendor_bridge_alerts', 'sms_ledger', 'sms_messages'] as $tb) $c->exec("DELETE FROM $tb WHERE tenant_id IN ($ti)");
    $c->exec("DELETE FROM sms_accounts WHERE tenant_id IN ($ti)");
    try { $c->exec("DELETE FROM tenant_customer_links WHERE tenant_id IN ($ti)"); } catch (Throwable $e) {}
    $c->exec("DELETE FROM tenants WHERE subdomain LIKE 'smsbtest%'");
    $c->exec("DELETE FROM platform_settings WHERE setting_key LIKE 'sms%'");
    foreach ($snapPS as $k => $v) $c->prepare('INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?)')->execute([$k, $v]);
};
$cleanup();
$GLOBALS['TEST_CLEANUPS'][] = $cleanup;

function runPhp(string $code): string {
    $tmp = tempnam(sys_get_temp_dir(), 'smsb_');
    file_put_contents($tmp, "<?php\n" . $code);
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1');
    @unlink($tmp);
    return trim((string)$out);
}
const VENDOR_ENV = "putenv('TENANT_MODE=on'); putenv('BMS_VENDOR_CONTEXT=1'); putenv('TENANT_BASE_DOMAIN=bms.bjptechnologies.co.tz');";
function call(string $file, array $post, bool $vendor = true): array {
    global $root, $uid;
    $env = $vendor ? VENDOR_ENV : "putenv('BMS_VENDOR_CONTEXT');";
    $out = runPhp("
        \$_SERVER['REQUEST_METHOD'] = 'POST'; \$_SERVER['HTTP_HOST'] = 'localhost';
        require '$root/roots.php';
        $env
        \$_SESSION['user_id'] = $uid; \$_SESSION['role_id'] = 1; \$_SESSION['is_admin'] = true;
        \$_SESSION['first_name'] = 'Test'; \$_SESSION['last_name'] = 'Admin'; \$_SESSION['user_role'] = 'Admin'; \$_SESSION['user_lang'] = 'en';
        \$_POST = \$_REQUEST = \$_GET = " . var_export($post, true) . ";
        \$_POST['_csrf'] = \$_SESSION['csrf_token'] = 'tok';
        ob_start(); include '$root/$file'; \$o = ob_get_clean();
        \$p = strpos(\$o, '{'); echo \$p === false ? \$o : substr(\$o, \$p);
    ");
    $j = json_decode($out, true);
    if (!is_array($j)) { $p = strrpos($out, "\n{"); $j = $p !== false ? json_decode(substr($out, $p + 1), true) : null; }
    return is_array($j) ? $j : ['success' => false, 'message' => $out];
}
function vendorRun(string $php): string {
    global $root;
    return runPhp("\$_SERVER['HTTP_HOST'] = 'localhost'; require '$root/roots.php'; " . VENDOR_ENV . " require_once '$root/core/vendor_bridge.php'; global \$pdo; $php");
}
function setProv(float $tzs): void {
    getControlPdo()->prepare("INSERT INTO platform_settings (setting_key, setting_value) VALUES ('sms_provider_balance', ?)
                              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()")->execute([(string)$tzs]);
}
function makeInvoice(int $cust, array $lines): array {
    global $pdo, $wid;
    $items = [];
    foreach ($lines as $l) $items[] = $l + ['quantity' => 1, 'unit' => 'job', 'tax_rate' => 0, 'discount_percent' => 0, 'description' => ''];
    $r = call('api/account/save_invoice.php', ['customer_id' => $cust, 'invoice_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+7 days')),
        'currency' => 'TZS', 'warehouse_id' => $wid, 'notes' => 'SMSB-TEST', 'items' => $items]);
    $id = (int)($r['invoice_id'] ?? 0) ?: (int)$pdo->query("SELECT MAX(invoice_id) FROM invoices WHERE notes = 'SMSB-TEST' AND customer_id = $cust")->fetchColumn();
    call('api/account/review_invoice.php', ['invoice_id' => $id]);
    call('api/account/approve_invoice.php', ['invoice_id' => $id]);
    return $pdo->query("SELECT invoice_id, invoice_number, grand_total, status FROM invoices WHERE invoice_id = $id")->fetch(PDO::FETCH_ASSOC) ?: ['invoice_id' => 0, 'invoice_number' => '', 'grand_total' => 0];
}
function pay(int $invoiceId, float $amount): array {
    global $bank;
    return call('api/account/record_payment.php', ['invoice_id' => $invoiceId, 'amount' => $amount, 'payment_date' => date('Y-m-d'),
        'payment_method' => 'bank_transfer', 'status' => 'completed', 'received_into_account_id' => $bank, 'reference_number' => 'SMSB-TEST']);
}
$outbox = fn(int $inv) => $pdo->query("SELECT * FROM vendor_bridge_outbox WHERE invoice_id = $inv")->fetch(PDO::FETCH_ASSOC) ?: null;
$alerts = function (string $ref) use ($c) { $s = $c->prepare("SELECT kind, message FROM vendor_bridge_alerts WHERE invoice_ref = ? AND resolved_at IS NULL"); $s->execute([$ref]); return $s->fetchAll(PDO::FETCH_ASSOC); };
$credits = fn(int $tid) => $c->query("SELECT * FROM sms_ledger WHERE tenant_id = $tid AND type = 'credit' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

foreach (['sms_cost_per_part' => '11', 'sms_min_margin' => '2'] as $k => $v) smsWalletSettingSet($k, $v);
setProv(1000000);   // NextSMS holds TSh 1,000,000 ≈ 90,909 SMS
require_once __DIR__ . '/_sms_alloc_helper.php'; smsTestAllocate(10000);   // gives come only from the BMS allocation

section('The SMS bundle service');
$svc = ['is_service' => '1', 'track_inventory' => '0', 'unit' => 'job', 'status' => 'active', 'warehouse_id' => (string)$wid, 'cost_price' => '0', 'sms_bundle_sent' => '1'];
$r = call('api/create_nip_product.php', $svc + ['product_name' => 'SMSB-TEST SMS 1000', 'selling_price' => '15000', 'sms_bundle_parts' => '1000']);
$bundle = (int)($r['product_id'] ?? 0);
ok($bundle && vsbParts($pdo, $bundle) === 1000, 'a BJP service marked "1,000 SMS per unit"', json_encode($r));
$r = call('api/create_nip_product.php', $svc + ['product_name' => 'SMSB-TEST Cheap SMS', 'selling_price' => '10000', 'sms_bundle_parts' => '1000']);
$cheap = (int)($r['product_id'] ?? 0);
ok($cheap && vsbParts($pdo, $cheap) === 1000, 'a second bundle priced at TSh 10 per SMS (below cost + margin)');
$r = call('api/create_nip_product.php', $svc + ['product_name' => 'SMSB-TEST Bad', 'selling_price' => '1000', 'sms_bundle_parts' => '12.5']);
ok(empty($r['success']) && !$pdo->query("SELECT 1 FROM products WHERE product_name = 'SMSB-TEST Bad'")->fetchColumn(), 'a fractional SMS-per-unit is refused and nothing is saved', json_encode($r));
$r = call('api/create_nip_product.php', $svc + ['product_name' => 'SMSB-TEST Both', 'selling_price' => '1000', 'sms_bundle_parts' => '100', 'is_subscription' => '1', 'subscription_flag_sent' => '1',
    'price_terms' => json_encode([['term_label' => '1 Month', 'duration_value' => 1, 'duration_unit' => 'month', 'price' => 1000, 'is_default' => 1]])]);
ok(empty($r['success']) && !$pdo->query("SELECT 1 FROM products WHERE product_name = 'SMSB-TEST Both'")->fetchColumn(), 'a service cannot be both a subscription and an SMS bundle', json_encode($r));
$r = call('api/create_nip_product.php', $svc + ['product_name' => 'SMSB-TEST Plain', 'selling_price' => '1000'], false);
$plainTenant = (int)($r['product_id'] ?? 0);
ok($plainTenant && vsbParts($pdo, $plainTenant) === null, 'outside BJP\'s install the field is ignored (no bundle)');
$j = call('api/account/get_service_price_terms.php', ['product_id' => $bundle]);
ok(($j['sms_bundle_parts'] ?? null) === 1000, 'editing the service loads its SMS per unit', json_encode($j));
$upd = fn(string $parts) => call('api/update_nip_product.php', $svc + ['product_id' => $bundle, 'product_name' => 'SMSB-TEST SMS 1000', 'selling_price' => '15000', 'sms_bundle_parts' => $parts]);
$r = $upd('');
ok(!empty($r['success']) && vsbParts($pdo, $bundle) === null, 'emptying the field unmarks it', json_encode($r));
$r = $upd('1000');
ok(!empty($r['success']) && vsbParts($pdo, $bundle) === 1000, 'and it can be marked again');

// Customers and companies.
$pdo->beginTransaction();
$cust1 = vlCreateCustomer($pdo, ['customer_name' => 'SMSB-TEST Duka One'], $uid);
$cust2 = vlCreateCustomer($pdo, ['customer_name' => 'SMSB-TEST Not Linked'], $uid);
$pdo->commit();
$mkTenant = function (string $s) use ($c): int {
    $c->prepare("INSERT INTO tenants (company_name, subdomain, db_name, db_username, db_password_encrypted, owner_email, status) VALUES (?, ?, 'none', 'none', 'x', ?, 'active')")
      ->execute(["SMSB-TEST $s", $s, "$s@example.com"]);
    return (int)$c->lastInsertId();
};
$t1 = $mkTenant('smsbtest1');
vlSetTenantCustomer($t1, $cust1, 'test', 'SMSB-TEST Duka One');
$line = fn(int $pid, string $name, float $price, int $qty) => ['product_id' => $pid, 'product_name' => $name, 'unit_price' => $price, 'quantity' => $qty];

section('Paid in full → SMS given once');
ok((int)smsWalletAccount($t1)['enabled'] === 0, 'the company starts with SMS off');
$inv = makeInvoice($cust1, [$line($bundle, 'SMSB-TEST SMS 1000', 15000, 2)]);
ok($inv['invoice_id'] && (float)$inv['grand_total'] === 30000.0, "invoice {$inv['invoice_number']}: 2 × SMS 1000 = 30,000");
$r = pay($inv['invoice_id'], 10000);
ok(!empty($r['success']) && smsWalletBalance($t1) === 0 && $outbox($inv['invoice_id']) === null, 'a part payment gives nothing', json_encode($r));
$r = pay($inv['invoice_id'], 20000);
ok(!empty($r['success']) && smsWalletBalance($t1) === 2000, 'paid in full: 2,000 SMS given', json_encode($r) . ' ' . json_encode($outbox($inv['invoice_id'])));
$cr = $credits($t1);
ok(count($cr) === 1 && $cr[0]['reference'] === $inv['invoice_number'] && (float)$cr[0]['amount'] === 30000.0 && $cr[0]['created_by'] === 'BJP invoice bridge', 'one credit: reference = invoice number, TSh 30,000, by the bridge');
ok((int)smsWalletAccount($t1)['enabled'] === 1, 'buying SMS from BJP switches SMS on for the company');
ok(($outbox($inv['invoice_id'])['status'] ?? '') === 'done' && !$alerts($inv['invoice_number']), 'outbox done, no alert');
vendorRun("vendorOnInvoicesSettled(\$pdo, [{$inv['invoice_id']}]); vendorBridgeRetry(\$pdo); vbProcessInvoice(\$pdo, {$inv['invoice_id']});");
ok(smsWalletBalance($t1) === 2000 && count($credits($t1)) === 1, 'running the bridge again never gives twice');

section('A voided payment only alerts');
$payId = (int)$pdo->query("SELECT p.payment_id FROM payments p LEFT JOIN payment_allocations pa ON pa.payment_id = p.payment_id
                            WHERE (p.invoice_id = {$inv['invoice_id']} OR (pa.target_type = 'invoice' AND pa.target_id = {$inv['invoice_id']})) AND p.status = 'completed'
                         ORDER BY p.payment_id DESC LIMIT 1")->fetchColumn();
$r = call('api/account/void_payment.php', ['payment_id' => $payId, 'reason' => 'SMSB-TEST void']);
$al = $alerts($inv['invoice_number']);
ok(!empty($r['success']) && count($al) === 1 && $al[0]['kind'] === 'payment_voided' && strpos($al[0]['message'], '2000 SMS') !== false, 'voided: the super admin is alerted (names the SMS)', json_encode($r));
ok(smsWalletBalance($t1) === 2000, 'nothing is taken back automatically');

section('Price below cost + margin');
$inv2 = makeInvoice($cust1, [$line($cheap, 'SMSB-TEST Cheap SMS', 10000, 1)]);
pay($inv2['invoice_id'], 10000);
$al = $alerts($inv2['invoice_number']);
ok(smsWalletBalance($t1) === 2000 && ($outbox($inv2['invoice_id'])['status'] ?? '') === 'alerted' && ($al[0]['kind'] ?? '') === 'apply_failed' && stripos($al[0]['message'] ?? '', 'below cost') !== false,
   'sold at TSh 10 per SMS: nothing given, alert says why', json_encode($al));

section('Not enough NextSMS stock → retried after the top-up');
setProv(1000);   // ≈ 90 SMS, but the company already holds 2,000
$inv3 = makeInvoice($cust1, [$line($bundle, 'SMSB-TEST SMS 1000', 15000, 1)]);
pay($inv3['invoice_id'], 15000);
ok(smsWalletBalance($t1) === 2000 && ($outbox($inv3['invoice_id'])['status'] ?? '') === 'pending' && ($alerts($inv3['invoice_number'])[0]['kind'] ?? '') === 'apply_failed', 'no stock: nothing given, alert, kept for retry');
setProv(1000000);
vendorRun('vendorBridgeRetry($pdo);');
ok(smsWalletBalance($t1) === 3000 && ($outbox($inv3['invoice_id'])['status'] ?? '') === 'done' && !$alerts($inv3['invoice_number']), 'after the NextSMS top-up the retry gives 1,000 and closes the alert');

section('Customer not linked');
$inv4 = makeInvoice($cust2, [$line($bundle, 'SMSB-TEST SMS 1000', 15000, 1)]);
pay($inv4['invoice_id'], 15000);
ok(($outbox($inv4['invoice_id'])['status'] ?? '') === 'alerted' && ($alerts($inv4['invoice_number'])[0]['kind'] ?? '') === 'not_linked', 'paid but not linked: alert, nothing given');
$t2 = $mkTenant('smsbtest2');
vlSetTenantCustomer($t2, $cust2, 'test', 'SMSB-TEST Not Linked');
vendorRun("vendorRequeueCustomer(\$pdo, $cust2);");
ok(smsWalletBalance($t2) === 1000 && ($outbox($inv4['invoice_id'])['status'] ?? '') === 'done', 'once linked, the SMS are given');

section('Subscription and SMS on one invoice');
$r = call('api/create_nip_product.php', array_diff_key($svc, ['sms_bundle_sent' => 1]) + ['product_name' => 'SMSB-TEST BMS Plan', 'selling_price' => '0', 'is_subscription' => '1',
    'price_terms' => json_encode([['term_label' => '1 Month', 'duration_value' => 1, 'duration_unit' => 'month', 'price' => 10000, 'is_default' => 1]])]);
$sub = (int)($r['product_id'] ?? 0);
$termId = (int)(sptForProduct($pdo, $sub)[0]['term_id'] ?? 0);
$inv5 = makeInvoice($cust1, [['product_id' => $sub, 'product_name' => 'SMSB-TEST BMS Plan', 'unit_price' => 10000, 'quantity' => 1, 'price_term_id' => $termId],
                             $line($bundle, 'SMSB-TEST SMS 1000', 15000, 1)]);
pay($inv5['invoice_id'], 25000);
$months = (int)$c->query("SELECT COALESCE(SUM(duration_months),0) FROM tenant_payments WHERE tenant_id = $t1 AND source_ref = " . $c->quote($inv5['invoice_number']))->fetchColumn();
ok($sub && $months === 1 && smsWalletBalance($t1) === 4000 && ($outbox($inv5['invoice_id'])['status'] ?? '') === 'done', 'one month added and 1,000 SMS given from the same invoice', json_encode($outbox($inv5['invoice_id'])));
