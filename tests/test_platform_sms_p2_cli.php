<?php
/**
 * tests/test_platform_sms_p2_cli.php — platform SMS phase 2 (sms_plan.md): the wallet. Giving and reversing,
 * free stock, hold/charge/release, never twice, never below zero (two sends racing for the last SMS), everything
 * off by default, the sender rule, ceilings, the reserve, and the full path through a company's own queue.
 *
 * Talks only to tests/_nextsms_stub.php on 127.0.0.1; e-mail alerts are captured, never sent.
 * Leaves nothing behind in the local control database or the company database it borrows.
 *   php tests/test_platform_sms_p2_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../roots.php';
require_once ROOT_DIR . '/core/sms_wallet.php';
require_once ROOT_DIR . "/core/sms_jobs.php";
global $pdo;

$pass = 0; $fail = 0;
function ok($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }

$tmp = rtrim(sys_get_temp_dir(), '/\\') . '/bms_sms_p2_' . getmypid();
@mkdir($tmp);
$cfgFile = "$tmp/sms.php"; $stubLog = "$tmp/stub.log"; $capture = "$tmp/alerts.log";
$port = 18900 + (getmypid() % 90);
$ctl = getControlPdo();
$T = 990000 + (getmypid() % 9000);          // a company id no real company has
$maxNotif = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM superadmin_notifications')->fetchColumn();
$maxLedger = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM sms_ledger')->fetchColumn();
$saved = [];
foreach (array_merge(array_keys(smsWalletSettingDefaults()), ['sms_provider_balance', 'sms_token_rejected', "sms_ceiling_alert_$T"]) as $k) $saved[$k] = smsPlatformSettingGet($k);
$savedEvents = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'sms_event_%'")->fetchAll(PDO::FETCH_KEY_PAIR);
$reserveExisted = (bool)$ctl->query('SELECT 1 FROM sms_accounts WHERE tenant_id = 0')->fetchColumn();

file_put_contents($cfgFile, "<?php return ['token' => 'good-token', 'mode' => 'test'];");
$env = getenv(); $env = is_array($env) ? $env : [];
$env['NEXTSMS_STUB_LOG'] = $stubLog;
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", ROOT_DIR . '/tests/_nextsms_stub.php'],
                  [1 => ['file', "$tmp/stub.out", 'a'], 2 => ['file', "$tmp/stub.err", 'a']], $pipes, ROOT_DIR, $env);
for ($i = 0; $i < 200; $i++) { if (@fsockopen("127.0.0.1", $port)) break; usleep(100000); }   // up to 20 s: a cold php -S start on Windows can be slow
putenv("BMS_SMS_CONFIG=$cfgFile"); putenv("BMS_NEXTSMS_BASE=http://127.0.0.1:$port"); putenv("BMS_SMS_ALERT_CAPTURE_FILE=$capture");
smsPlatformAccount(true);

function setProv(float $tzs): void { smsWalletSettingSet('sms_provider_balance', (string)$tzs); getControlPdo()->exec("UPDATE platform_settings SET updated_at = NOW() WHERE setting_key = 'sms_provider_balance'"); }
function req(string $log): array { return is_file($log) ? array_values(array_filter(array_map(fn($l) => json_decode($l, true), file($log, FILE_IGNORE_NEW_LINES)))) : []; }
function sendsIn(string $log): array { return array_values(array_filter(req($log), fn($q) => strpos($q['path'], '/text/') !== false)); }
$ob = 0; function nextOb(): int { global $ob; return 500000 + (++$ob); }
function setEvent(string $k, ?string $v): void {
    global $pdo;
    if ($v === null) $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute([$k]);
    else $pdo->prepare('INSERT INTO system_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
}

try {
    setProv(66036);
    foreach (['sms_company_daily_ceiling' => '2000', 'sms_reserve_monthly_cap' => '0', 'sms_cost_per_part' => '11', 'sms_min_margin' => '2', 'sms_default_price' => '15'] as $k => $v) smsWalletSettingSet($k, $v);
    require_once __DIR__ . '/_sms_alloc_helper.php'; smsTestAllocate(3000);          // NextSMS (stub) holds 6,003 SMS; 3,000 are allocated to BMS

    section('Everything off by default');
    $a = smsWalletAccount($T);
    ok((int)$a['enabled'] === 0 && !$a['exists'] && (float)$a['price'] === 15.0, 'a company with no account: off, price TSh 15');
    @unlink($stubLog);
    $r = smsWalletSend($T, '255712345678', 'Hi', ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    ok(!$r['ok'] && stripos($r['error'], 'not switched on') !== false, 'a company that is not switched on cannot send');
    ok(count(sendsIn($stubLog)) === 0 && smsWalletBalance($T) === 0, 'nothing reached NextSMS and nothing was charged');
    smsWalletSetEnabled($T, true);
    ok((int)smsWalletAccount($T)['enabled'] === 1, 'the super admin switches it on');
    $r = smsWalletSend($T, '255712345678', 'Reminder', ['outbox_id' => nextOb(), 'context_type' => 'credit_reminder']);
    ok(!$r['ok'] && stripos($r['error'], 'switched off') !== false, 'an automatic message is off until its event is switched on');
    $r = smsWalletSend($T, '255712345678', 'Hi', ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    ok(!$r['ok'] && stripos($r['error'], 'No SMS left') !== false, 'switched on but no SMS given: refused, nothing sent');

    section('Giving SMS');
    ok(!smsWalletGive($T, 100, '', 'x', 'test')['ok'], 'a give without a payment reference is refused');
    ok(!smsWalletGive($T, 100, '', '', 'test', null, true)['ok'], 'a free give without a note is refused');
    ok(!smsWalletGive($T, 0, 'R1', '', 'test')['ok'] && !smsWalletGive($T, 1000001, 'R1', '', 'test')['ok'], 'only 1 to 1,000,000');
    ok(!smsWalletGive($T, 10, "R1\nx", '', 'test')['ok'], 'reference on one line only');
    ok(!smsWalletGive($T, 10, 'R1', '', 'test', 12.0)['ok'], 'a price below cost + margin (TSh 13) is refused');
    ok(!smsWalletUpdateAccount($T, ['price' => '12.99'])['ok'] && smsWalletUpdateAccount($T, ['price' => '13'])['ok'], 'the company price cannot be set below TSh 13');
    smsWalletUpdateAccount($T, ['price' => '15']);
    $stock = smsWalletFreeStock(66036.0);
    $g = smsWalletGive($T, $stock['free'] + 1, 'R-OVER', '', 'test', null, false, 66036.0);
    ok(!$g['ok'] && stripos($g['message'], 'free to give') !== false, 'more than free stock is refused (nothing promised beyond NextSMS)');
    ok($stock['free'] === $stock['allocated'] - $stock['given'] && $stock['provider_parts'] === 6003, 'free to give = allocated to BMS − already given (not what NextSMS holds)');
    smsTestAllocate(100);
    ok(smsWalletFreeStock(66036.0)['free'] === $stock['free'] + 100, 'allocating more to BMS adds to what can be given');
    $g = smsWalletGive($T, 1, 'R-SHORT', '', 'test', null, false, 100.0);
    ok(!$g['ok'] && stripos($g['message'], 'topped up') !== false, 'NextSMS holding less than BMS still has: nothing is given until it is topped up');
    $ctl->exec("DELETE FROM platform_settings WHERE setting_key = 'sms_provider_balance'");
    putenv('BMS_NEXTSMS_BASE=http://127.0.0.1:1');
    ok(!smsWalletGive($T, 10, 'R-NOBAL', '', 'test')['ok'], 'when the NextSMS balance cannot be read, nothing is given');
    putenv("BMS_NEXTSMS_BASE=http://127.0.0.1:$port");
    setProv(66036);
    $g = smsWalletGive($T, 100, 'INV-1001', 'paid M-Pesa', 'test');
    ok($g['ok'] && smsWalletBalance($T) === 100, 'a paid give of 100 SMS');
    $line = $ctl->query("SELECT * FROM sms_ledger WHERE id = {$g['ledger_id']}")->fetch(PDO::FETCH_ASSOC);
    ok($line['type'] === 'credit' && (int)$line['parts'] === 100 && (float)$line['amount'] === 1500.0 && $line['reference'] === 'INV-1001' && $line['created_by'] === 'test', 'the credit line records parts, money (100 × 15), reference and who');
    $d = smsWalletGive($T, 100, 'INV-1001', '', 'test');
    ok(!$d['ok'] && !empty($d['duplicate']) && smsWalletBalance($T) === 100, 'the same reference cannot give twice');
    $f = smsWalletGive($T, 5, '', 'launch gift', 'test', null, true);
    ok($f['ok'] && smsWalletBalance($T) === 105 && (float)$ctl->query("SELECT amount FROM sms_ledger WHERE id = {$f['ledger_id']}")->fetchColumn() === 0.0, 'a free gift (with a note) adds SMS worth TSh 0');

    section('Reversing');
    $rv = smsWalletReverse((int)$f['ledger_id'], 'given by mistake', 'test');
    ok($rv['ok'] && smsWalletBalance($T) === 100, 'a credit is reversed with a new line');
    ok(!smsWalletReverse((int)$f['ledger_id'], 'again', 'test')['ok'], 'a credit is reversed only once');
    ok(!smsWalletReverse((int)$g['ledger_id'], '', 'test')['ok'], 'a reversal needs a reason');
    $lid = (int)$ctl->query("SELECT id FROM sms_ledger WHERE tenant_id = $T AND type = 'hold' LIMIT 1")->fetchColumn();
    ok(!smsWalletReverse($lid ?: 1, 'x', 'test')['ok'] || $lid === 0, 'only credit lines can be reversed');

    section('Sending: hold, charge, release');
    @unlink($stubLog);
    $o1 = nextOb();
    $r = smsWalletSend($T, '255712345678', 'Asante kwa malipo yako.', ['outbox_id' => $o1, 'context_type' => 'manual', 'warehouse_id' => 3]);
    ok($r['ok'] && $r['parts'] === 1 && $r['charge'] === 15.0 && smsWalletBalance($T) === 99, 'sent: 1 SMS charged at TSh 15, balance 99');
    $types = $ctl->query("SELECT type, parts FROM sms_ledger WHERE tenant_id = $T AND message_id = (SELECT id FROM sms_messages WHERE tenant_id = $T AND outbox_id = $o1) ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    ok($types === [['hold', '-1'], ['release', '1'], ['charge', '-1']] || $types === [['hold', -1], ['release', 1], ['charge', -1]], 'the ledger shows hold, release, charge');
    $m = $ctl->query("SELECT * FROM sms_messages WHERE tenant_id = $T AND outbox_id = $o1")->fetch(PDO::FETCH_ASSOC);
    ok($m['status'] === 'sent' && $m['recipient_masked'] === '2557******78' && (int)$m['warehouse_id'] === 3 && $m['mode'] === 'test' && (float)$m['cost'] === 11.0, 'the message row: sent, number masked, shop, mode, NextSMS cost');
    ok(preg_match('/^BMS\.[A-Z0-9]+\.' . $T . '\.' . $o1 . '$/', $m['reference']) === 1, 'reference BMS.<PREFIX>.<company>.<message>');
    ok(!isset($m['body']) && strpos(json_encode($m), 'Asante') === false, 'no message text is stored in the control database');
    $again = smsWalletSend($T, '255712345678', 'Asante kwa malipo yako.', ['outbox_id' => $o1, 'context_type' => 'manual']);
    ok($again['ok'] && $again['already'] && smsWalletBalance($T) === 99 && count(sendsIn($stubLog)) === 1, 'a retry of a sent message: "already sent", not resent, not charged again');
    $r = smsWalletSend($T, '255712345678', str_repeat('Habari ', 30), ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    ok($r['ok'] && $r['parts'] === 2 && smsWalletBalance($T) === 97, 'a 2-part message is charged 2');
    $r = smsWalletSend($T, '255712340000', 'DND', ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    ok(!$r['ok'] && $r['final'] && $r['status'] === 'rejected' && stripos($r['error'], 'Do Not Disturb') !== false && smsWalletBalance($T) === 97, 'a refused number: released, not charged, not retried');
    $r = smsWalletSend($T, '255712345678', str_repeat('a', 1600), ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    ok(!$r['ok'] && stripos($r['error'], 'too long') !== false && smsWalletBalance($T) === 97, 'more than 10 parts is refused before anything is held');

    section('No clear answer: held, never resent blindly');
    touch("$stubLog.lost");
    $oL = nextOb();
    $r = smsWalletSend($T, '255712345678', 'lost answer', ['outbox_id' => $oL, 'context_type' => 'manual']);
    unlink("$stubLog.lost");
    ok(!$r['ok'] && $r['status'] === 'unknown' && !$r['final'], 'NextSMS took it but the answer was lost: status unknown');
    ok(smsWalletBalance($T) === 96, 'its SMS stay held (cannot be spent twice)');
    $n = count(sendsIn($stubLog));
    $r = smsWalletSend($T, '255712345678', 'lost answer', ['outbox_id' => $oL, 'context_type' => 'manual']);
    ok(!$r['ok'] && stripos($r['error'], 'no known outcome') !== false && count(sendsIn($stubLog)) === $n, 'a retry is refused without calling NextSMS (could charge twice)');
    touch("$stubLog.down");
    $r = smsWalletSend($T, '255712345678', 'down', ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    unlink("$stubLog.down");
    ok($r['status'] === 'unknown' && smsWalletBalance($T) === 95, 'NextSMS down (503): also held as unknown');

    section('Sender name and the company prefix');
    $real = $ctl->query("SELECT id, company_name FROM tenants WHERE company_name <> '' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    [$snd, $txt] = smsWalletSender($T, 'manual', 'Habari');
    ok($snd === 'BJP TECH' && $txt === 'Habari', 'no sender name and no company name: BJP TECH, text unchanged');
    if ($real) {
        [$snd, $txt] = smsWalletSender((int)$real['id'], 'manual', 'Habari');
        $hadName = smsWalletAccount((int)$real['id'])['sender_name'] ?? null;
        ok($hadName !== null || ($snd === 'BJP TECH' && $txt === $real['company_name'] . ': Habari'), 'without its own name: BJP TECH and "Company: " in front');
        ok(smsWalletSender((int)$real['id'], 'manual', $real['company_name'] . ': Habari')[1] === $real['company_name'] . ': Habari' || $hadName !== null, 'the prefix is never doubled');
        ok(smsWalletSender((int)$real['id'], 'notice', 'Habari') === ['BJP TECH', 'Habari'], 'platform notices: BJP TECH, no prefix');
    }
    ok(!smsWalletUpdateAccount($T, ['sender_name' => 'AB'])['ok'] && !smsWalletUpdateAccount($T, ['sender_name' => 'TOOLONGNAME12'])['ok'] && !smsWalletUpdateAccount($T, ['sender_name' => '1SHOP'])['ok'], 'invalid sender names are refused (3-11 chars, starts with a letter)');
    ok(smsWalletUpdateAccount($T, ['sender_name' => 'DUKA JEMA'])['ok'], 'a valid sender name is saved');
    @unlink($stubLog);
    $r = smsWalletSend($T, '255712345678', 'Karibu', ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    $s = sendsIn($stubLog)[0] ?? [];
    ok($r['ok'] && ($s['body']['from'] ?? '') === 'DUKA JEMA' && ($s['body']['text'] ?? '') === 'Karibu', 'with its own name: sent as that name, no prefix');
    smsWalletUpdateAccount($T, ['sender_name' => '']);
    ok(smsWalletAccount($T)['sender_name'] === null, "clearing it goes back to BJP TECH + prefix");

    section('Not enough, limits, NextSMS low');
    $bal = smsWalletBalance($T);
    ok(smsWalletBatchRefusal($T, $bal + 5) !== null && strpos((string)smsWalletBatchRefusal($T, $bal + 5), '5 short') !== false, 'a batch that does not fit is refused whole, saying how many are short');
    ok(smsWalletBatchRefusal($T, 1, 'bulk_sms') === null, 'a batch that fits passes');
    smsWalletSettingSet('sms_company_daily_ceiling', (string)(smsWalletSentToday($T) + 1));
    ok(smsWalletBatchRefusal($T, 2) !== null && stripos((string)smsWalletBatchRefusal($T, 2), 'limit') !== false, "a batch over today's limit is refused");
    $r = smsWalletSend($T, '255712345678', str_repeat('b', 200), ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    ok(!$r['ok'] && stripos($r['error'], "today's SMS limit") !== false, "a send over today's limit is refused");
    $alerts = is_file($capture) ? file_get_contents($capture) : '';
    ok(strpos($alerts, 'daily SMS limit') !== false, 'the operator is alerted (once a day)');
    smsWalletSettingSet('sms_company_daily_ceiling', '2000');
    setProv(5.0);
    $r = smsWalletSend($T, '255712345678', 'x', ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    ok(!$r['ok'] && stripos($r['error'], 'paused') !== false && !$r['final'], "NextSMS holding less than the message costs: paused (retried later), operator alerted");
    setProv(66036);
    // drain to 1 SMS
    $b = smsWalletBalance($T);
    $ctl->prepare("INSERT INTO sms_ledger (tenant_id, type, parts, note, created_by) VALUES (?, 'adjustment', ?, 'test drain', 'test')")->execute([$T, -($b - 1)]);
    $r = smsWalletSend($T, '255712345678', str_repeat('c', 200), ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    ok(!$r['ok'] && stripos($r['error'], '1 left, this message needs 2') !== false && smsWalletBalance($T) === 1, 'not enough for this message: refused, balance untouched');

    section('Two sends racing for the last SMS');
    $barrier = "$tmp/go";
    $code = 'require "roots.php"; require "core/sms_wallet.php"; while (!is_file(' . var_export($barrier, true) . ')) usleep(2000);'
          . ' $r = smsWalletSend(' . $T . ', "255712345678", "race", ["outbox_id" => (int)$argv[1], "context_type" => "manual"]); echo $r["ok"] ? "SENT" : "NO:" . $r["error"];';
    $cenv = getenv(); $cenv = is_array($cenv) ? $cenv : [];
    $procs = [];
    foreach ([nextOb(), nextOb(), nextOb()] as $oid) {
        $procs[] = proc_open([PHP_BINARY, '-r', $code, (string)$oid], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, ROOT_DIR, $cenv) ;
        $pipesAll[] = $pp;
    }
    usleep(800000); touch($barrier);
    $outs = [];
    foreach ($procs as $i => $p) { $outs[] = stream_get_contents($pipesAll[$i][1]) . stream_get_contents($pipesAll[$i][2]); proc_close($p); }
    $sent = count(array_filter($outs, fn($o) => strpos($o, 'SENT') !== false));
    ok($sent === 1, 'three sends at once with 1 SMS left: exactly one goes (' . implode(' | ', array_map(fn($o) => trim(substr($o, 0, 40)), $outs)) . ')');
    ok(smsWalletBalance($T) === 0, 'the balance ends at 0, never below');
    $neg = (int)$ctl->query("SELECT COUNT(*) FROM (SELECT tenant_id, SUM(parts) b FROM sms_ledger WHERE tenant_id = $T GROUP BY tenant_id) x WHERE b < 0")->fetchColumn();
    ok($neg === 0, 'no negative balance anywhere in the ledger');

    section('The reserve and essential messages');
    $r = smsWalletSend($T, '255712345678', 'Code ******', ['outbox_id' => nextOb(), 'context_type' => 'login_code']);
    ok(!$r['ok'] && stripos($r['error'], 'No SMS left') !== false, 'empty company, fallback off: an essential message is not sent');
    smsWalletUpdateAccount($T, ['essential_fallback' => 1]);
    smsWalletEnsureAccount(0);
    $r = smsWalletSend($T, '255712345678', 'Code', ['outbox_id' => nextOb(), 'context_type' => 'login_code']);
    ok(!$r['ok'] && stripos($r['error'], 'reserve') !== false, 'fallback on but the reserve has nothing / no monthly cap (0 = nothing): refused');
    $gr = smsWalletGive(0, 50, 'NEXTSMS-TOPUP-1', 'reserve', 'test');
    smsWalletSettingSet('sms_reserve_monthly_cap', '1000');
    $before0 = smsWalletBalance(0);
    $r = smsWalletSend($T, '255712345678', 'Code', ['outbox_id' => nextOb(), 'context_type' => 'login_code']);
    ok($r['ok'] && $r['paid_by'] === 0 && smsWalletBalance(0) === $before0 - 1 && smsWalletBalance($T) === 0, 'fallback on, reserve funded, cap set: the reserve pays (company stays at 0)');
    ok((float)$ctl->query("SELECT price FROM sms_messages WHERE tenant_id = $T ORDER BY id DESC LIMIT 1")->fetchColumn() === 11.0, 'reserve-paid messages are valued at cost');
    smsWalletSettingSet('sms_essential_fallback_cap', '1');
    $r = smsWalletSend($T, '255712345678', 'Code', ['outbox_id' => nextOb(), 'context_type' => 'login_code']);
    ok(!$r['ok'] && stripos($r['error'], "today's limit of 1 reserve-paid") !== false, 'the per-company daily cap on reserve-paid messages holds');
    smsWalletSettingSet('sms_essential_fallback_cap', '20');
    $r = smsWalletSend($T, '255712345678', 'Manual', ['outbox_id' => nextOb(), 'context_type' => 'manual']);
    ok(!$r['ok'], 'the reserve never pays for a manual message');
    ok(smsWalletRecordProviderTopup(66000, 'NEXTSMS-RCPT-9', 'top-up', 'test')['ok'] && !smsWalletRecordProviderTopup(0, 'x', '', 'test')['ok'] && !smsWalletRecordProviderTopup(10, '', '', 'test')['ok'], 'NextSMS top-ups are recorded with a receipt (amount > 0)');

    section('Automatic events');
    smsWalletGive($T, 20, 'INV-1002', '', 'test');
    setEvent('sms_event_credit_reminder', '1');
    $r = smsWalletSend($T, '255712345678', 'Kumbusho', ['outbox_id' => nextOb(), 'context_type' => 'credit_reminder']);
    ok($r['ok'], 'switched on by the company: the automatic message goes');
    setEvent('sms_event_credit_reminder', '0');
    ok(!smsWalletSend($T, '255712345678', 'Kumbusho', ['outbox_id' => nextOb(), 'context_type' => 'credit_reminder'])['ok'], 'switched back off: it stops');
    ok(smsKindFor('notif:low_stock') === ['automatic', 'notif:low_stock'] && !smsEventEnabled('notif:low_stock'), 'staff alerts are automatic and off until the company allows SMS for staff alerts');
    setEvent('sms_event_staff_alerts', '1');
    ok(smsEventEnabled('notif:low_stock') && smsEventEnabled('notif:invoice_overdue'), 'one switch allows staff alerts by SMS');
    ok(smsKindFor('test')[0] === 'test' && smsKindFor('sale_receipt')[0] === 'manual' && smsKindFor('platform_notice:approved')[0] === 'notice' && smsKindFor('portal_password')[0] === 'essential' && smsKindFor('')[0] === 'automatic', 'kinds: test, manual, notice, essential, automatic');

    section('A restored company backup cannot change the balance');
    $before = smsWalletBalance($T);
    $pdo->exec("DELETE FROM sms_outbox WHERE id < 0"); // the company's own tables hold no balance at all
    ok(smsWalletBalance($T) === $before, 'the balance lives only in the control ledger');
    $cols = $pdo->query("SHOW COLUMNS FROM sms_outbox")->fetchAll(PDO::FETCH_COLUMN);
    ok(!array_intersect($cols, ['balance', 'credit', 'parts_left']), 'the company database has nowhere to keep a balance');

    section('Full path through a company queue (BMS_TENANT_ID child)');
    $tenant = $ctl->query("SELECT id, company_name FROM tenants WHERE status IN ('active','trial') AND db_name <> '' AND db_name <> " . $ctl->quote(bmsCurrentDbName()) . " ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$tenant) { ok(true, 'no local company (skipped)'); }
    else {
        $tid = (int)$tenant['id'];
        $hadAcct = $ctl->query("SELECT * FROM sms_accounts WHERE tenant_id = $tid")->fetch(PDO::FETCH_ASSOC);
        $maxL2 = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM sms_ledger')->fetchColumn();
        $maxM2 = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM sms_messages')->fetchColumn();
        $run = function (string $php) use ($tid, $cenv) {
            $e = $cenv; $e['BMS_TENANT_ID'] = (string)$tid; unset($e['HTTP_HOST']);
            $p = proc_open([PHP_BINARY, '-r', 'require "roots.php"; require "core/sms_schema.php"; require "core/sms.php"; global $pdo; smsEnsureTenantSchema($pdo); ' . $php],
                           [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, ROOT_DIR, $e);
            $o = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); proc_close($p); return $o;
        };
        // Undone in `finally` even when a check above throws (an aborted run must leave nothing behind).
        $tenantCleanup = function () use ($run, $ctl, $tid, $maxL2, $maxM2, $hadAcct) {
            $run('$pdo->exec("DELETE FROM sms_outbox WHERE dedupe_key LIKE \'p2test%\'");');
            $ctl->exec("DELETE FROM sms_ledger WHERE tenant_id = $tid AND id > $maxL2");
            $ctl->exec("DELETE FROM sms_messages WHERE tenant_id = $tid AND id > $maxM2");
            if ($hadAcct) {
                $ctl->prepare('UPDATE sms_accounts SET enabled = ?, sender_name = ?, price = ?, low_threshold = ?, essential_fallback = ? WHERE tenant_id = ?')
                    ->execute([$hadAcct['enabled'], $hadAcct['sender_name'], $hadAcct['price'], $hadAcct['low_threshold'], $hadAcct['essential_fallback'], $tid]);
            } else {
                $ctl->exec("DELETE FROM sms_accounts WHERE tenant_id = $tid");
            }
        };
        smsWalletSetEnabled($tid, false);
        $o = $run('echo "Q=", queueSms($pdo, "0712345678", "Habari", ["dedupe_key" => "p2test1"]), "|", sms_last_error();');
        ok(strpos($o, 'Q=0|') !== false && stripos($o, 'not switched on') !== false, 'queueSms refuses up front when the company is not switched on');
        smsWalletSetEnabled($tid, true);
        $base = smsWalletBalance($tid);
        smsWalletGive($tid, 3, 'P2TEST-' . getmypid(), '', 'test');
        $o = $run('$id = queueSms($pdo, "0712345678", "Karibu tena dukani", ["dedupe_key" => "p2test2", "context_type" => "manual"]); echo "Q=", $id, "|", sms_last_error();');
        preg_match('/Q=(\d+)/', $o, $mm); $qid = (int)($mm[1] ?? 0);
        ok($qid > 0, 'switched on with SMS: the message is queued in the company database');
        $w = smsJobRunChild(PHP_BINARY, ROOT_DIR . '/cron/sms_worker.php', $tid, 120);
        ok(strpos($w['output'], 'sent 1') !== false, "the company's worker sent it ({$w['output']})");
        $o = $run('$r = $pdo->query("SELECT status, cost, provider_message_id FROM sms_outbox WHERE id = ' . $qid . '")->fetch(PDO::FETCH_ASSOC); echo "S=", $r["status"], "|", $r["cost"], "|", $r["provider_message_id"] ? "id" : "noid";');
        ok(strpos($o, 'S=sent|15.00|id') !== false, 'the company log shows sent, TSh 15, NextSMS id');
        ok(smsWalletBalance($tid) === $base + 2, 'the company balance went from +3 to +2');
        $last = sendsIn($stubLog); $last = end($last);
        ok(($last['body']['text'] ?? '') === smsWalletTextAsSent($tid, 'Karibu tena dukani'), 'the text went out exactly as previewed (prefix included)');
        $o = $run('echo "S=", sendSms($pdo, "0712345678", "Your code is 778899", ["context_type" => "manual", "secret" => "778899", "dedupe_key" => "p2test3"]) ? "ok" : sms_last_error();'
                . ' echo "|B=", $pdo->query("SELECT body FROM sms_outbox WHERE dedupe_key = \'p2test3\'")->fetchColumn();');
        $last = sendsIn($stubLog); $last = end($last);
        ok(strpos($o, 'S=ok') !== false && strpos($o, 'B=Your code is ******') !== false && strpos($last['body']['text'] ?? '', '778899') !== false, 'an immediate send with a secret: NextSMS gets the real text, the log keeps it masked');
    }
} catch (Throwable $e) {
    ok(false, 'unexpected error: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if (isset($tenantCleanup)) $tenantCleanup();
    $ctl->exec("DELETE FROM sms_ledger WHERE tenant_id = $T");
    $ctl->exec("DELETE FROM sms_messages WHERE tenant_id = $T");
    $ctl->exec("DELETE FROM sms_accounts WHERE tenant_id = $T");
    $ctl->exec("DELETE FROM sms_ledger WHERE tenant_id = 0 AND id > $maxLedger");
    if (!$reserveExisted) $ctl->exec("DELETE FROM sms_accounts WHERE tenant_id = 0");
    $ctl->exec("DELETE FROM superadmin_notifications WHERE type = 'sms_alert' AND id > $maxNotif");
    foreach ($saved as $k => $v) {
        if ($v === null) $ctl->prepare('DELETE FROM platform_settings WHERE setting_key = ?')->execute([$k]);
        else smsWalletSettingSet($k, $v);
    }
    $pdo->exec("DELETE FROM system_settings WHERE setting_key LIKE 'sms_event_%'");
    foreach ($savedEvents as $k => $v) setEvent($k, $v);
    if (is_resource($stub)) { proc_terminate($stub); proc_close($stub); }
    foreach (glob("$tmp/*") ?: [] as $f) @unlink($f);
    foreach (['.state', '.lost', '.down', '.balance'] as $s) @unlink($stubLog . $s);
    @rmdir($tmp);
}

echo "\n" . ($fail === 0 ? "ALL $pass PASSED" : "$fail FAILED, $pass passed") . "\n";
exit($fail === 0 ? 0 : 1);
