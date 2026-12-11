<?php
/**
 * tests/test_platform_sms_allocation_cli.php — the BMS allocation (core/sms_wallet.php). The NextSMS account is
 * shared with other systems and resale, so the super admin allocates SMS to BMS; companies are given SMS only from
 * that allocation, and the allocation can never be more than NextSMS holds.
 *
 * Uses a company id no real company has; leaves nothing behind in the control database.
 *   php tests/test_platform_sms_allocation_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../roots.php';
require_once ROOT_DIR . '/core/sms_wallet.php';
require_once ROOT_DIR . '/core/sms_delivery.php';

$pass = 0; $fail = 0;
function ok($c, $m, $d = null) { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m\n"; if ($d !== null) echo '      ' . substr(json_encode($d), 0, 400) . "\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }

$ctl = getControlPdo();
$T = 980000 + (getmypid() % 9000);
$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/bms_sms_alloc_' . getmypid();
@mkdir($tmp);
$capture = "$tmp/alerts.log";
$maxAlloc  = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM sms_allocations')->fetchColumn();
$maxLedger = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM sms_ledger')->fetchColumn();
$maxNotif  = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM superadmin_notifications')->fetchColumn();
$saved = [];
foreach (array_merge(array_keys(smsWalletSettingDefaults()), ['sms_provider_balance', 'sms_stock_check_day', 'sms_free_stock_alert']) as $k) $saved[$k] = smsPlatformSettingGet($k);
$reserveExisted = (bool)$ctl->query('SELECT 1 FROM sms_accounts WHERE tenant_id = 0')->fetchColumn();
file_put_contents("$tmp/sms.php", "<?php return ['token' => 'alloc-test-token', 'mode' => 'test'];");
putenv("BMS_SMS_CONFIG=$tmp/sms.php"); putenv('BMS_NEXTSMS_BASE=http://127.0.0.1:1'); putenv("BMS_SMS_ALERT_CAPTURE_FILE=$capture");
smsPlatformAccount(true);

try {
    foreach (['sms_cost_per_part' => '11', 'sms_min_margin' => '2', 'sms_default_price' => '15', 'sms_company_daily_ceiling' => '2000'] as $k => $v) smsWalletSettingSet($k, $v);
    $base = smsWalletFreeStock(11000.0);   // NextSMS holds TZS 11,000 = 1,000 SMS at cost
    $A0 = $base['allocated']; $R0 = max(0, $base['bms_remaining']);

    section('Nothing in the account belongs to BMS until it is allocated');
    ok(array_key_exists('outside', $base) && !array_key_exists('others', $base), 'no "kept for other systems" figure any more');
    ok(!array_key_exists('sms_other_systems_share', smsWalletSettingDefaults()), 'the LMS / Vikundi setting is gone');
    ok($base['provider_parts'] === 1000 && $base['outside'] === 1000 - $R0, 'NextSMS 1,000 SMS; not allocated to BMS = NextSMS − what BMS still has');

    section('Allocating');
    $r = smsAllocationRecord('allocate', 0, '', '', 'test', 11000.0);
    ok(!$r['ok'], 'zero SMS refused');
    $r = smsAllocationRecord('allocate', 10, "A\nB", '', 'test', 11000.0);
    ok(!$r['ok'], 'reference on one line only');
    $room = 1000 - $R0;
    $r = smsAllocationRecord('allocate', $room + 1, '', '', 'test', 11000.0);
    ok(!$r['ok'] && stripos($r['message'], 'at most ' . number_format($room)) !== false, 'more than NextSMS holds is refused, saying how many can be allocated', $r);
    $r = smsAllocationRecord('allocate', 600, 'NS-RCPT-1', 'for BMS companies', 'superadmin:test', 11000.0);
    $s = smsWalletFreeStock(11000.0);
    ok($r['ok'] && $s['allocated'] === $A0 + 600 && $s['free'] === $base['free'] + 600, 'allocate 600: allocated and free each go up by 600', [$r, $s]);
    ok($s['outside'] === $base['outside'] - 600, 'and NextSMS not allocated to BMS goes down by 600');
    $line = $ctl->query('SELECT * FROM sms_allocations WHERE id = ' . (int)$r['id'])->fetch(PDO::FETCH_ASSOC);
    ok($line['type'] === 'allocate' && (int)$line['parts'] === 600 && (float)$line['provider_tzs'] === 11000.0 && (int)$line['provider_parts'] === 1000
       && $line['reference'] === 'NS-RCPT-1' && $line['created_by'] === 'superadmin:test', 'the line keeps parts, the NextSMS balance at that moment, reference and who');
    $r = smsAllocationRecord('allocate', 1000 - $R0 - 600 + 1, '', '', 'test', 11000.0);
    ok(!$r['ok'], 'a second allocation that would pass what NextSMS holds is refused');
    $r = smsAllocationRecord('allocate', 10, '', '', 'test', null);
    ok(!$r['ok'] && stripos($r['message'], 'cannot be read') !== false, 'NextSMS balance unreadable: nothing allocated');

    section('Giving only from the allocation');
    smsWalletSetEnabled($T, true);
    $s = smsWalletFreeStock(11000.0);
    $g = smsWalletGive($T, $s['free'] + 1, 'ALLOC-OVER-' . getmypid(), '', 'test', null, false, 11000.0);
    ok(!$g['ok'] && stripos($g['message'], 'free to give') !== false && stripos($g['message'], 'Allocate more') !== false, 'more than is free in the allocation is refused', $g);
    $g = smsWalletGive($T, 200, 'ALLOC-G1-' . getmypid(), 'paid', 'test', null, false, 11000.0);
    $s2 = smsWalletFreeStock(11000.0);
    ok($g['ok'] && $s2['free'] === $s['free'] - 200 && $s2['bms_remaining'] === $s['bms_remaining'], 'give 200: free down 200, BMS remaining unchanged (still not sent)', [$g, $s2]);
    ok($s2['companies'] >= 200, 'the 200 show as held by companies');

    section('Returning to NextSMS');
    ok(!smsAllocationRecord('return', 10, '', '', 'test', 11000.0)['ok'], 'a return needs a note');
    $r = smsAllocationRecord('return', $s2['free'] + 1, '', 'too many', 'test', 11000.0);
    ok(!$r['ok'] && stripos($r['message'], 'free in the BMS allocation') !== false, 'SMS already given cannot be returned', $r);
    $r = smsAllocationRecord('return', 100, '', 'needed for resale', 'test', 11000.0);
    $s3 = smsWalletFreeStock(11000.0);
    ok($r['ok'] && $s3['free'] === $s2['free'] - 100 && $s3['outside'] === $s2['outside'] + 100, 'return 100: free down 100, NextSMS not allocated up 100', [$r, $s3]);
    ok((int)$ctl->query('SELECT parts FROM sms_allocations WHERE id = ' . (int)$r['id'])->fetchColumn() === -100, 'a return is a negative line');
    $r = smsAllocationRecord('return', 5, '', 'x', 'test', null);
    ok($r['ok'], 'a return does not need NextSMS to answer');
    $hist = smsAllocationHistory(5);
    ok(count($hist) >= 3 && $hist[0]['type'] === 'return', 'the history lists the newest first');

    section('Other systems use the account: BMS not covered');
    $s = smsWalletFreeStock(1100.0);   // NextSMS fell to 100 SMS
    ok($s['short'] === max(0, $s['bms_remaining']) - 100 && $s['covered'] === false, 'NextSMS short by what BMS still has minus 100', $s);
    $g = smsWalletGive($T, 1, 'ALLOC-G2-' . getmypid(), '', 'test', null, false, 1100.0);
    ok(!$g['ok'] && stripos($g['message'], 'topped up') !== false, 'not covered: nothing more is given', $g);
    smsPlatformSettingPut('sms_provider_balance', '1100');
    $ctl->exec("UPDATE platform_settings SET updated_at = NOW() WHERE setting_key = 'sms_provider_balance'");
    @unlink($capture);
    // NextSMS is unreachable here, so the stock check uses the balance just cached (TZS 1,100 = 100 SMS).
    $k = smsStockCheck(true);
    $mail = is_file($capture) ? (string)file_get_contents($capture) : '';
    ok($k['state'] === 'uncovered' && stripos($mail, 'not covered') !== false, 'the daily stock check alerts: BMS allocation not covered', [$k, substr($mail, 0, 200)]);
} catch (Throwable $e) {
    ok(false, 'unexpected: ' . $e->getMessage());
} finally {
    $ctl->exec("DELETE FROM sms_allocations WHERE id > $maxAlloc");
    $ctl->exec("DELETE FROM superadmin_notifications WHERE id > $maxNotif");
    $ctl->exec("DELETE FROM sms_ledger WHERE tenant_id = $T");
    $ctl->exec("DELETE FROM sms_ledger WHERE tenant_id = 0 AND id > $maxLedger");
    $ctl->exec("DELETE FROM sms_accounts WHERE tenant_id = $T");
    if (!$reserveExisted) $ctl->exec('DELETE FROM sms_accounts WHERE tenant_id = 0');
    foreach ($saved as $k => $v) {
        if ($v === null) $ctl->prepare('DELETE FROM platform_settings WHERE setting_key = ?')->execute([$k]);
        else smsPlatformSettingPut($k, $v);
    }
    @unlink($capture); @unlink("$tmp/sms.php"); @rmdir($tmp);
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
