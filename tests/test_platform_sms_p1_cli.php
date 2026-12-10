<?php
/**
 * tests/test_platform_sms_p1_cli.php — platform SMS phase 1 (sms_plan.md): the NextSMS v2 client, the server
 * token file, test mode, the wrong-token stop, references, balance, reports/logs and scripts/sms_check.php.
 *
 * Talks only to tests/_nextsms_stub.php on 127.0.0.1 (nothing leaves this machine; no mail is sent).
 * Runs against the local control database and leaves nothing behind.
 *   php tests/test_platform_sms_p1_cli.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../roots.php';
require_once ROOT_DIR . '/core/sms.php';
require_once ROOT_DIR . '/core/sms_platform.php';

$pass = 0; $fail = 0;
function ok($c, $m) { global $pass, $fail; if ($c) { $pass++; echo "  \u{2713} $m\n"; } else { $fail++; echo "  \u{2717} $m\n"; } }
function section($t) { echo "\n\u{2500}\u{2500} $t\n"; }

$tmp     = rtrim(sys_get_temp_dir(), '/\\') . '/bms_sms_p1_' . getmypid();
@mkdir($tmp);
$cfgFile = "$tmp/sms.php";
$stubLog = "$tmp/stub.log";
$capture = "$tmp/alerts.log";
$port    = 18000 + (getmypid() % 900);
$ctl     = getControlPdo();
$prevBlock = smsPlatformSettingGet('sms_token_rejected');
$maxNotif  = (int)$ctl->query('SELECT COALESCE(MAX(id),0) FROM superadmin_notifications')->fetchColumn();

function writeCfg(string $file, array $cfg): void
{
    file_put_contents($file, '<?php return ' . var_export($cfg, true) . ';');
    smsPlatformAccount(true);
}
function stubRequests(string $log): array
{
    if (!is_file($log)) return [];
    return array_values(array_filter(array_map(fn($l) => json_decode($l, true), file($log, FILE_IGNORE_NEW_LINES))));
}

// Start the stand-in.
$env = getenv(); $env = is_array($env) ? $env : [];
$env['NEXTSMS_STUB_LOG'] = $stubLog;
$stub = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", ROOT_DIR . '/tests/_nextsms_stub.php'],
                  [1 => ['file', "$tmp/stub.out", 'a'], 2 => ['file', "$tmp/stub.err", 'a']], $pipes, ROOT_DIR, $env);
for ($i = 0; $i < 200; $i++) { if (@fsockopen("127.0.0.1", $port)) break; usleep(100000); }   // up to 20 s: a cold php -S start on Windows can be slow

putenv("BMS_SMS_CONFIG=$cfgFile");
putenv("BMS_NEXTSMS_BASE=http://127.0.0.1:$port");
putenv("BMS_SMS_ALERT_CAPTURE_FILE=$capture");

try {
    section('The server file');
    @unlink($cfgFile); smsPlatformAccount(true);
    ok(!smsPlatformConfigured(), 'no file = not configured');
    ok(strpos((string)smsPlatformRefusal(), $cfgFile) !== false, 'the refusal names the file to create');
    $r = smsPlatformSend('BJP TECH', ['255712345678'], 'hi');
    ok($r['error'] !== null && $r['refused'] === true && count(stubRequests($stubLog)) === 0, 'nothing is sent and NextSMS is not contacted');
    writeCfg($cfgFile, ['token' => 'PASTE-THE-NEXTSMS-API-TOKEN-HERE', 'mode' => 'test']);
    ok(!smsPlatformConfigured(), 'the example placeholder token counts as not configured');
    writeCfg($cfgFile, ['token' => 'good-token']);
    ok(smsPlatformConfigured() && smsPlatformMode() === 'test', 'a token with no mode = test mode');
    writeCfg($cfgFile, ['token' => 'good-token', 'mode' => ' LIVE ']);
    ok(smsPlatformMode() === 'live', "'LIVE' (any case, spaces) = live");
    writeCfg($cfgFile, ['token' => 'good-token', 'mode' => 'live!']);
    ok(smsPlatformMode() === 'test', 'anything but the word live = test (fail safe)');
    putenv('BMS_NEXTSMS_BASE=http://evil.example.com');
    ok(nextsmsBaseUrl() === BMS_NEXTSMS_BASE, 'a stand-in address off this machine is ignored (the token never leaves)');
    putenv("BMS_NEXTSMS_BASE=http://127.0.0.1:$port");
    ok(nextsmsBaseUrl() === "http://127.0.0.1:$port", 'a stand-in on 127.0.0.1 is used');

    section('Sending (test mode)');
    writeCfg($cfgFile, ['token' => 'good-token', 'mode' => 'test']);
    @unlink($stubLog);
    $r = smsPlatformSend('BJP TECH', ['255712345678'], 'Habari, malipo yamepokelewa.', 'BMS.TEST.7.1');
    $req = stubRequests($stubLog);
    ok($r['error'] === null && $r['mode'] === 'test', 'accepted');
    ok(($req[0]['path'] ?? '') === '/api/sms/v2/test/text/single', 'test mode uses the TEST address (nothing sent or charged)');
    ok(($req[0]['token'] ?? '') === 'good-token', 'Authorization: Bearer <token>');
    ok(($req[0]['body']['from'] ?? '') === 'BJP TECH' && ($req[0]['body']['to'] ?? []) === ['255712345678'] && ($req[0]['body']['reference'] ?? '') === 'BMS.TEST.7.1', 'from, to and reference are sent');
    $one = $r['results']['255712345678'] ?? null;
    ok($one && $one['ok'] && $one['parts'] === 1 && is_string($one['message_id']) && $one['price'] === 11.0, 'per-number result: accepted, 1 part, id as text, price');
    $r = smsPlatformSend('BJP TECH', ['255712340000', '255712349999', '255712345678'], 'x');
    ok(!$r['results']['255712340000']['ok'] && $r['results']['255712340000']['reason'] === 'number on Do Not Disturb', 'a DND number is refused, in plain words');
    ok(!$r['results']['255712349999']['ok'] && $r['results']['255712345678']['ok'], 'one refused number does not fail the others');
    ok(nextsmsResults(['messages' => [['to' => '255712345678', 'status' => ['groupName' => '']]]])['255712345678']['ok'] === false, 'no status = not accepted (never charged blind)');
    @unlink($stubLog);
    $many = []; for ($i = 0; $i < 250; $i++) $many[] = '2557' . str_pad((string)(10000000 + $i), 8, '0', STR_PAD_LEFT);
    $r = smsPlatformSend('BJP TECH', $many, 'bulk');
    ok(count(stubRequests($stubLog)) === 3 && count($r['results']) === 250, '250 numbers go in 3 requests of up to 100');
    $r = smsPlatformSend('BJP TECH', [str_repeat('1', 0) . '255712345678', '+255 712 345 678'], 'dup');
    ok(count($r['results']) === 1, 'the same number twice is sent once');
    @unlink($stubLog);
    $r = smsPlatformSendMulti('BJP TECH', [['to' => '255712345678', 'text' => 'Asha, deni TSh 5,000'], ['to' => '255712345679', 'text' => 'Juma, deni TSh 7,000']], 'BMS.TEST.7.0');
    $req = stubRequests($stubLog);
    ok(($req[0]['path'] ?? '') === '/api/sms/v2/test/text/multi' && count($req[0]['body']['messages'] ?? []) === 2, 'a different text per person goes through multi');
    ok(count($r['results']) === 2 && $r['results']['255712345679']['ok'], 'multi results per number');
    ok(smsPlatformSend('BJP TECH', ['255712345678'], str_repeat('a', 200))['results']['255712345678']['parts'] === 2, "the charged parts are NextSMS's own smsCount");

    section('Live mode, outages');
    writeCfg($cfgFile, ['token' => 'good-token', 'mode' => 'live']);
    @unlink($stubLog);
    smsPlatformSend('BJP TECH', ['255712345678'], 'live');
    ok((stubRequests($stubLog)[0]['path'] ?? '') === '/api/sms/v2/text/single', 'live mode uses the real address');
    touch("$stubLog.down");
    $r = smsPlatformSend('BJP TECH', ['255712345678', '255712345679'], 'down');
    ok($r['error'] !== null && $r['http'] === 503 && count($r['unsent']) === 2 && !$r['results'], 'NextSMS down: error, HTTP 503, every number reported unsent');
    unlink("$stubLog.down");
    $many = []; for ($i = 0; $i < 150; $i++) $many[] = '2557' . str_pad((string)(20000000 + $i), 8, '0', STR_PAD_LEFT);
    $r = nextsmsSendSingle('good-token', 'BJP TECH', $many, 'x', '', false);
    ok($r['error'] === null && count($r['results']) === 150, 'chunks continue while NextSMS answers');

    section('Balance');
    ok(smsPlatformBalance()['amount'] === 66036.0, 'the balance is read');
    file_put_contents("$stubLog.balance", '1234.5');
    ok(smsPlatformBalance()['amount'] === 1234.5, 'the balance follows NextSMS');
    unlink("$stubLog.balance");

    section('Reports and logs (never the shared inbox)');
    @unlink("$stubLog.state");
    $r = smsPlatformSend('BJP TECH', ['255712345678', '255712348888'], 'report me', 'BMS.TEST.9.42');
    $idOk = $r['results']['255712345678']['message_id']; $idBad = $r['results']['255712348888']['message_id'];
    ok(smsPlatformReportByMessageId($idOk)[0] === 'delivered', 'a delivered message reads delivered by its id');
    $u = smsPlatformReportByMessageId($idBad);
    ok($u[0] === 'undelivered' && stripos((string)$u[1], 'not delivered in time') !== false, 'an expired one reads undelivered, with the reason');
    ok(smsPlatformReportByMessageId('999')[0] === 'pending', 'an id NextSMS does not know yet = pending');
    $lg = smsPlatformLogsByReference('BMS.TEST.9.42');
    ok($lg['found'] && count($lg['results']) === 2, 'a send is found in the logs by its reference');
    ok(!smsPlatformLogsByReference('BMS.TEST.9.43')['found'], 'an unknown reference is not found');
    $inboxCalls = array_filter(stubRequests($stubLog), fn($q) => $q['path'] === '/api/v2/reports' && strpos((string)$q['query'], 'messageId=') === false);
    ok(count($inboxCalls) === 0, 'the report inbox (reports without a messageId) is never read');

    section('References');
    writeCfg($cfgFile, ['token' => 'good-token', 'mode' => 'test', 'ref_prefix' => 'demo-1']);
    ok(smsPlatformReference(7, 123) === 'BMS.DEMO1.7.123', 'BMS.<PREFIX>.<company>.<message>, prefix cleaned to capitals');
    ok(smsPlatformParseReference('BMS.DEMO1.7.123') === ['prefix' => 'DEMO1', 'tenant_id' => 7, 'message_id' => 123], 'our reference is read back');
    ok(smsPlatformParseReference('LMS.PROD.7.123') === null && smsPlatformParseReference('VK-12-34') === null && smsPlatformParseReference('bms.x.1.2') === null, "LMS's and Vikundi's references are not ours");
    ok(strlen(smsPlatformReference(2147483647, 999999999999)) <= 50, 'at most 50 characters');
    writeCfg($cfgFile, ['token' => 'good-token', 'mode' => 'test']);
    ok(preg_match('/^BMS\.[A-Z0-9]+\.1\.2$/', smsPlatformReference(1, 2)) === 1, 'default prefix from the control database name');

    section('A wrong token stops every send');
    writeCfg($cfgFile, ['token' => 'bad-token', 'mode' => 'test']);
    $ctl->prepare("DELETE FROM platform_settings WHERE setting_key = 'sms_token_rejected'")->execute();
    @unlink($stubLog); @unlink($capture);
    $r = smsPlatformSend('BJP TECH', ['255712345678'], 'x');
    ok($r['http'] === 401 && $r['error'] !== null, 'NextSMS answers 401');
    ok(smsPlatformTokenBlocked() !== null, 'the refusal is recorded');
    $stored = (string)smsPlatformSettingGet('sms_token_rejected');
    ok(strpos($stored, 'bad-token') === false && strpos($stored, smsPlatformTokenFingerprint()) !== false, 'only a fingerprint is stored, never the token');
    $calls = count(stubRequests($stubLog));
    $r2 = smsPlatformSend('BJP TECH', ['255712345678'], 'again');
    ok($r2['refused'] === true && count(stubRequests($stubLog)) === $calls, 'the next send is refused WITHOUT contacting NextSMS (no lock-out of the server)');
    ok(smsPlatformBalance()['error'] !== null && count(stubRequests($stubLog)) === $calls, 'balance reads stop too');
    $alerts = is_file($capture) ? file($capture, FILE_IGNORE_NEW_LINES) : [];
    ok(count($alerts) === 1 && stripos($alerts[0], 'refused the platform SMS token') !== false, 'the operators are e-mailed once (captured in tests)');
    ok(strpos(implode('', $alerts), 'bad-token') === false, 'the e-mail never contains the token');
    $bell = $ctl->query("SELECT COUNT(*) FROM superadmin_notifications WHERE type = 'sms_alert' AND id > $maxNotif")->fetchColumn();
    ok((int)$bell === 1, 'one bell notification');
    smsPlatformAlert('NextSMS refused the platform SMS token', 'again');
    ok((int)$ctl->query("SELECT COUNT(*) FROM superadmin_notifications WHERE type = 'sms_alert' AND id > $maxNotif")->fetchColumn() === 1, 'the same alert rings once a day');
    writeCfg($cfgFile, ['token' => 'good-token', 'mode' => 'test']);
    ok(smsPlatformTokenBlocked() === null && smsPlatformSend('BJP TECH', ['255712345678'], 'x')['error'] === null, 'a new token in the file lifts the stop by itself');

    section('scripts/sms_check.php');
    $e = getenv(); $e = is_array($e) ? $e : [];
    $e['BMS_SMS_CONFIG'] = $cfgFile; $e['BMS_NEXTSMS_BASE'] = "http://127.0.0.1:$port"; unset($e['HTTP_HOST']);
    @unlink($stubLog);
    $p = proc_open([PHP_BINARY, ROOT_DIR . '/scripts/sms_check.php', '--to=0712345678'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, ROOT_DIR, $e);
    $out = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); fclose($pp[1]); fclose($pp[2]); $x = proc_close($p);
    ok($x === 0 && strpos($out, 'Every check passed.') !== false, 'every check passes with a good token');
    ok(strpos($out, 'good-token') === false, 'the token is never printed');
    $sends = array_filter(stubRequests($stubLog), fn($q) => strpos($q['path'], '/text/') !== false);
    ok(count($sends) === 1 && strpos(array_values($sends)[0]['path'], '/test/') !== false, 'its test message uses the TEST address');
    writeCfg($cfgFile, ['token' => 'good-token', 'mode' => 'live']);
    @unlink($stubLog);
    $p = proc_open([PHP_BINARY, ROOT_DIR . '/scripts/sms_check.php', '--to=0712345678'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, ROOT_DIR, $e);
    $out = stream_get_contents($pp[1]) . stream_get_contents($pp[2]); fclose($pp[1]); fclose($pp[2]); proc_close($p);
    $sends = array_values(array_filter(stubRequests($stubLog), fn($q) => strpos($q['path'], '/text/') !== false));
    ok(count($sends) === 1 && strpos($sends[0]['path'], '/test/') !== false && strpos($out, 'mode: live') !== false, 'even in live mode the check sends to the TEST address');
    @unlink($cfgFile);
    $p = proc_open([PHP_BINARY, ROOT_DIR . '/scripts/sms_check.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp, ROOT_DIR, $e);
    $out = stream_get_contents($pp[1]); fclose($pp[1]); fclose($pp[2]); $x = proc_close($p);
    ok($x === 1 && strpos($out, 'FAIL  the file exists') !== false, 'a missing file fails the check');
} catch (Throwable $e) {
    ok(false, 'unexpected error: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    if ($prevBlock === null) $ctl->prepare("DELETE FROM platform_settings WHERE setting_key = 'sms_token_rejected'")->execute();
    else smsPlatformSettingPut('sms_token_rejected', $prevBlock);
    $ctl->exec("DELETE FROM superadmin_notifications WHERE type = 'sms_alert' AND id > $maxNotif");
    if (is_resource($stub)) { proc_terminate($stub); proc_close($stub); }
    foreach (glob("$tmp/*") ?: [] as $f) @unlink($f);
    foreach (glob("$tmp/.*") ?: [] as $f) if (is_file($f)) @unlink($f);
    @rmdir($tmp);
}

echo "\n" . ($fail === 0 ? "ALL $pass PASSED" : "$fail FAILED, $pass passed") . "\n";
exit($fail === 0 ? 0 : 1);
