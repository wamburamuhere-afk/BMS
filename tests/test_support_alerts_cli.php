<?php
/**
 * tests/test_support_alerts_cli.php — support requests are never missed: company name on every
 * request (main system too), bell + email for each one, failed emails shown and retried, default
 * agent, "Take it", urgent day and night, repeated reminders, and the Reply button in the inbox.
 *
 *   php tests/test_support_alerts_cli.php
 *
 * CLI ONLY, needs the control database. Emails are captured, never sent. Restores every row it touches.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }
$root = dirname(__DIR__);

if (($argv[1] ?? '') === 'worker') {   // one superadmin page or action, on the superadmin host
    $cfg = json_decode(base64_decode($argv[2]), true);
    define('SUPPORT_MAIL_CAPTURE_FILE', $cfg['capture']);
    require_once "$root/core/superadmin_auth.php";
    $_SERVER['HTTP_HOST'] = superadminHostLabel() . '.' . (tenantBaseDomain() ?: 'bms.local');
    $_SERVER['REQUEST_METHOD'] = $cfg['method'];
    $_SERVER['REQUEST_URI'] = '/support';
    superadminSessionReady();
    if ($cfg['auth']) $_SESSION['superadmin_id'] = $cfg['agent'];
    require_once "$root/helpers.php";
    $_GET = $cfg['get'];
    $_POST = $cfg['post'] + ['_csrf' => $cfg['csrf'] ? csrf_token() : 'wrong'];
    require "$root/{$cfg['file']}";
    exit;
}

$CAP = tempnam(sys_get_temp_dir(), 'mail');
define('SUPPORT_MAIL_CAPTURE_FILE', $CAP);
require_once "$root/roots.php";
require_once "$root/core/support_notify.php";
require_once "$root/core/support_inbox.php";
require_once "$root/core/superadmin_auth.php";
global $pdo;
$c = getControlPdo();

$pass = 0; $fail = 0;
function ok(string $what, bool $cond, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $what\n"; }
    else       { $fail++; echo "  FAIL  $what" . ($detail !== '' ? "\n          -> $detail" : '') . "\n"; }
}
function section(string $s): void { echo "\n== $s ==\n"; }
function mails(): array { global $CAP; return array_map(fn($l) => json_decode($l, true), file($CAP, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []); }
function clearMails(): void { global $CAP; file_put_contents($CAP, ''); }
function row(int $id): array { global $c; return $c->query("SELECT * FROM support_tickets WHERE id = $id")->fetch(PDO::FETCH_ASSOC); }
function bells(int $id): array { global $c; return $c->query("SELECT * FROM superadmin_notifications WHERE type = 'support_request' AND ref_id = $id ORDER BY id")->fetchAll(PDO::FETCH_ASSOC); }
function logs(int $id): array { global $c; return $c->query("SELECT * FROM support_mail_log WHERE ticket_id = $id ORDER BY id")->fetchAll(PDO::FETCH_ASSOC); }
function sa(string $file, array $get = [], array $post = [], array $o = []): string {
    global $CAP, $AG1;
    $cfg = ['file' => $file, 'get' => $get, 'post' => $post, 'method' => $post ? 'POST' : 'GET', 'capture' => $CAP, 'agent' => $o['agent'] ?? $AG1, 'auth' => $o['auth'] ?? true, 'csrf' => $o['csrf'] ?? true];
    return (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' worker ' . base64_encode(json_encode($cfg)) . ' 2>&1');
}

echo "\nBMS — Support alerts\n";
$tables = ['support_tickets', 'support_ticket_messages', 'support_mail_log', 'superadmin_notifications'];
$snaps = [];
foreach ($tables as $t) $snaps[$t] = $c->query("SELECT * FROM $t")->fetchAll(PDO::FETCH_ASSOC);
$keys = ['support_recipients', 'support_email', 'support_default_agent', 'support_jobs_last_ts', 'support_sla_urgent'];
$setSnap = [];
foreach ($keys as $k) { $st = $c->prepare('SELECT setting_value FROM platform_settings WHERE setting_key = ?'); $st->execute([$k]); $setSnap[$k] = $st->fetchColumn(); }
$maxNotif = (int)$pdo->query('SELECT COALESCE(MAX(notification_id),0) FROM notifications')->fetchColumn();
$c->exec("DELETE FROM superadmins WHERE email IN ('alert1@example.test','alert2@example.test')");
$c->exec("INSERT INTO superadmins (name, email, password_hash) VALUES ('Alert One','alert1@example.test','x'),('Alert Two','alert2@example.test','x')");
$AG1 = (int)$c->query("SELECT id FROM superadmins WHERE email = 'alert1@example.test'")->fetchColumn();
$AG2 = (int)$c->query("SELECT id FROM superadmins WHERE email = 'alert2@example.test'")->fetchColumn();
register_shutdown_function(function () use ($c, $pdo, $snaps, $setSnap, $maxNotif, $CAP) {
    foreach ($snaps as $t => $rows) {
        $c->exec("DELETE FROM $t");
        foreach ($rows as $r) { $cols = array_keys($r); $c->prepare("INSERT INTO $t (`" . implode('`,`', $cols) . "`) VALUES (" . rtrim(str_repeat('?,', count($cols)), ',') . ")")->execute(array_values($r)); }
    }
    foreach ($setSnap as $k => $v) {
        if ($v === false) $c->prepare('DELETE FROM platform_settings WHERE setting_key = ?')->execute([$k]);
        else $c->prepare('INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$k, $v]);
    }
    $c->exec("DELETE FROM superadmins WHERE email IN ('alert1@example.test','alert2@example.test')");
    $pdo->prepare("DELETE FROM notifications WHERE notification_id > ? AND event_key = 'support_request'")->execute([$maxNotif]);
    @unlink($CAP);
});
foreach ($tables as $t) $c->exec("DELETE FROM $t");
setPlatformSetting('support_recipients', 'team@example.test');
setPlatformSetting('support_email', 'Help@example.test');
setPlatformSetting('support_default_agent', '');
setPlatformSetting('support_sla_urgent', '2');
$uid = (int)$pdo->query('SELECT user_id FROM users WHERE is_active = 1 ORDER BY user_id LIMIT 1')->fetchColumn();
$MAIN = ['tenant_id' => 0, 'user_id' => $uid, 'name' => 'Main Person', 'email' => 'asker@example.test', 'role' => 'Admin', 'admin' => true];
$tenant = $c->query("SELECT id, company_name FROM tenants WHERE status <> 'deleted' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$good = ['subject' => 'System does not open', 'body' => 'Nothing opens since morning.', 'category' => 'problem', 'priority' => 'normal'];

section('1. Company name');
$a = supportRequestCreate($good, $MAIN, [])['id'];
$mainName = trim((string)get_setting('company_name', ''));
ok('main-system request is never "#0"', supportCompanyLabel(supportInboxGet($a)) !== '#0' && supportCompanyLabel(supportInboxGet($a)) !== '');
ok('it carries the main system\'s own company name', $mainName === '' || row($a)['company_label'] === $mainName);
ok('an old request without a name gets it from the scheduled job', (function () use ($c, $a, $mainName) { $c->exec("UPDATE support_tickets SET company_label = NULL WHERE id = $a"); supportStampMainCompany(); return row($a)['company_label'] === ($mainName ?: null); })());
ok('without any saved name it says what it is', str_contains(supportCompanyLabel(['tenant_id' => 0, 'company_name' => null]), 'Main system'));
if ($tenant) {
    $b = supportRequestCreate($good, ['tenant_id' => (int)$tenant['id']] + $MAIN, [])['id'];
    ok('registered company name saved with the request', row($b)['company_label'] === $tenant['company_name']);
}
ok('inbox can show only the main system\'s requests', array_unique(array_column(supportInboxList(['view' => 'all', 'tenant_id' => '0'], 1), 'tenant_id')) == [0]);

section('2. Bell + email for each new request and reply');
clearMails();
supportOnCreated($a, $good['body']);
$to = array_column(mails(), 'to');
ok('recipients list and support email are both alerted', in_array('team@example.test', $to, true) && in_array('Help@example.test', $to, true), json_encode($to));
ok('the person who asked gets "we received your request"', in_array('asker@example.test', $to, true));
ok('the bell rings, naming the request to open', count(bells($a)) === 1 && str_starts_with(bells($a)[0]['title'], 'New request'));
supportOnTenantReply($a, $uid, 'Main Person', 'more detail'); supportOnTenantReply($a, $uid, 'Main Person', 'and more');
ok('company replies ring once while unread, not once per message', count(bells($a)) === 2);
$c->exec("UPDATE superadmin_notifications SET is_read = 1");
supportOnTenantReply($a, $uid, 'Main Person', 'later');
ok('...and ring again after it was read', count(bells($a)) === 3);
ok('same address in two places gets one email', supportUniqueEmails(['A@x.test', 'a@x.test', 'bad', '']) === ['A@x.test']);

section('3. Failed emails are visible and retried');
$c->exec('DELETE FROM support_mail_log'); clearMails();
$GLOBALS['SUPPORT_MAIL_TEST_ERROR'] = 'SMTP connect() failed.';
$f = supportRequestCreate(['subject' => 'Mail is down'] + $good, $MAIN, [])['id'];
supportOnCreated($f, 'x');
ok('failure and reason recorded', count(logs($f)) === 3 && logs($f)[0]['status'] === 'failed' && logs($f)[0]['error'] === 'SMTP connect() failed.');
ok('inbox shows it as failed', (supportMailStates([$f])[$f]['status'] ?? '') === 'failed');
ok('not tried again before its time', supportMailRetry() === ['sent' => 0, 'failed' => 0]);
$c->exec("UPDATE support_mail_log SET next_try_at = NOW() - INTERVAL 1 MINUTE");
ok('stops after 2 failures in a row (server is down)', supportMailRetry() === ['sent' => 0, 'failed' => 2]);
$waits = $c->query("SELECT MAX(TIMESTAMPDIFF(MINUTE, NOW(), next_try_at)) FROM support_mail_log WHERE attempts = 2")->fetchColumn();
ok('waits longer after each failure', (int)$waits >= 19 && (int)$waits <= 20, (string)$waits);
unset($GLOBALS['SUPPORT_MAIL_TEST_ERROR']);
$c->exec("UPDATE support_mail_log SET next_try_at = NOW() - INTERVAL 1 MINUTE");
ok('sent once the mail server works again', supportMailRetry() === ['sent' => 3, 'failed' => 0] && count(mails()) === 3);
ok('never sent twice', supportMailRetry() === ['sent' => 0, 'failed' => 0] && supportMailRetry($f) === ['sent' => 0, 'failed' => 0]);
ok('inbox now shows it as emailed, and the stored body is gone', supportMailStates([$f])[$f]['status'] === 'sent' && logs($f)[0]['html'] === null);
$c->exec("UPDATE support_mail_log SET status='failed', html='x', next_try_at = NOW() - INTERVAL 1 MINUTE, created_at = NOW() - INTERVAL 4 DAY WHERE ticket_id = $f");
ok('emails older than 3 days are not sent on their own', supportMailRetry() === ['sent' => 0, 'failed' => 0]);

section('4. Assignment');
setPlatformSetting('support_default_agent', (string)$AG2);
$d = supportRequestCreate(['subject' => 'Auto assigned'] + $good, $MAIN, [])['id'];
ok('new request goes to the default agent', (int)row($d)['assigned_to'] === $AG2);
clearMails(); supportOnCreated($d, 'x');
ok('the agent is emailed as well as the team', in_array('alert2@example.test', array_column(mails(), 'to'), true) && in_array('team@example.test', array_column(mails(), 'to'), true));
$staff = supportRequestCreate(['subject' => 'Inside the company'] + $good, ['admin' => false] + $MAIN, [])['id'];
ok('a staff question to their own admin is not assigned to BJP', row($staff)['assigned_to'] === null);
supportRequestForward($staff, $MAIN, '');
ok('...until it is forwarded', (int)row($staff)['assigned_to'] === $AG2);
setPlatformSetting('support_default_agent', '99999999');
$g = supportRequestCreate(['subject' => 'Agent removed'] + $good, $MAIN, [])['id'];
ok('a default agent who no longer exists leaves it unassigned', $g > 0 && row($g)['assigned_to'] === null);
ok('Take it: the first agent gets it', supportInboxTake($g, $AG1)['ok'] && (int)row($g)['assigned_to'] === $AG1);
ok('Take it: a second agent cannot take it away', !supportInboxTake($g, $AG2)['ok'] && (int)row($g)['assigned_to'] === $AG1);
setPlatformSetting('support_default_agent', '');

section('5. Urgent counts day and night; reminders repeat');
$tz = new DateTimeZone('Africa/Dar_es_Salaam');
$due = fn(string $p) => supportSlaInfo(['created_at' => '2026-12-26 11:05:00', 'priority' => $p, 'first_response_at' => null, 'status' => 'open'], new DateTimeImmutable('2026-12-26 11:10', $tz))['due']->format('D H:i');
ok('urgent on Saturday 11:05 is due Saturday 13:05, not Monday', $due('urgent') === 'Sat 13:05', $due('urgent'));
ok('the others still wait for office hours', str_starts_with($due('high'), 'Mon'));
$u = supportRequestCreate(['subject' => 'Business stopped', 'priority' => 'urgent'] + $good, $MAIN, [])['id'];
$c->exec("UPDATE support_tickets SET created_at = NOW() - INTERVAL 3 HOUR WHERE id = $u");
$over = fn() => count(array_filter(logs($u), fn($l) => $l['kind'] === 'overdue' && $l['to_email'] === 'team@example.test'));
supportRunSlaReminders(); supportRunSlaReminders();
ok('one reminder now', $over() === 1);
$c->exec("UPDATE support_tickets SET sla_reminded_at = NOW() - INTERVAL 121 MINUTE WHERE id = $u"); supportRunSlaReminders();
ok('again 2 hours later', $over() === 2);
$c->exec("UPDATE support_tickets SET sla_reminded_at = NOW() - INTERVAL 121 MINUTE WHERE id = $u");
supportInboxReply($u, ['id' => $AG1, 'name' => 'Alert One'], 'We are on it.', false); supportRunSlaReminders();
ok('stops after the first reply', $over() === 2);
setPlatformSetting('support_jobs_last_ts', '0');
ok('jobs run at most once per 10 minutes, whoever calls them', supportRunJobs() === true && supportRunJobs() === false);

section('6. Answering the main system from the superadmin address');
$base = tenantBaseDomain();
$_SERVER['HTTP_HOST'] = superadminHostLabel() . '.' . ($base ?: 'bms.local');
if ($base) ok('the email link opens the main system, not the superadmin panel', supportTenantUrl(0, 'help?request=5') === "https://$base/help?request=5");
$keep = $GLOBALS['pdo']; unset($GLOBALS['pdo']);
$n0 = (int)$keep->query("SELECT COUNT(*) FROM notifications WHERE event_key = 'support_request' AND user_id = $uid")->fetchColumn();
supportOnAgentUpdate($u, 'reply', 'We are on it.');
$GLOBALS['pdo'] = $pdo = $keep;
ok('the person who asked is alerted inside BMS', (int)$pdo->query("SELECT COUNT(*) FROM notifications WHERE event_key = 'support_request' AND user_id = $uid")->fetchColumn() === $n0 + 1);
unset($_SERVER['HTTP_HOST']);

section('7. Superadmin pages');
$free = supportRequestCreate(['subject' => 'Free <b>one</b>'] + $good, $MAIN, [])['id'];
$html = sa('app/superadmin/support.php', ['view' => 'all']);
ok('no PHP warnings on the inbox', !preg_match('/(Warning|Notice|Deprecated|Fatal error):/', $html), substr(strip_tags($html), 0, 300));
ok('every open request has a Reply button that opens the reply box', substr_count($html, '#reply"><i class="bi bi-reply-fill') === count(supportInboxList(['view' => 'all'], 1)));
ok('a request waiting for BJP has the solid button, an answered one the outline', preg_match('~btn-primary" href="[^"]*id=' . $free . '#reply~', $html) && preg_match('~btn-outline-primary" href="[^"]*id=' . $u . '#reply~', $html));
$c->exec("UPDATE support_tickets SET status = 'closed' WHERE id = $u");
ok('a closed request has View', (bool)preg_match('~btn-outline-secondary" href="[^"]*id=' . $u . '"~', sa('app/superadmin/support.php', ['view' => 'closed'])));
ok('"Unassigned" with "Take it" instead of a dash', str_contains($html, 'js-take" data-id="' . $free . '"') && !str_contains($html, '>#0<'));
ok('the bell links to the request', str_contains($html, 'id=' . $a . '#reply"') && str_contains($html, 'bi-headset'));
$req = sa('app/superadmin/support_request.php', ['id' => (string)$f]);
ok('request page: no warnings, emails listed, "Send again" when one failed', !preg_match('/(Warning|Notice|Deprecated|Fatal error):/', $req) && str_contains($req, 'team@example.test') && str_contains($req, 'btnRetryMail'));
$set = sa('app/superadmin/support.php', ['tab' => 'settings']);
ok('settings: choose the default agent', str_contains($set, 'name="support_default_agent"') && str_contains($set, 'Alert Two'));
if (!supportMailConfigured()) ok('a clear warning while email is not set up', str_contains($html, 'alert-danger') && str_contains($set, 'alert-danger'));
$A = 'actions/superadmin_support_inbox.php';
ok('Take it works through the endpoint', str_contains(sa($A, [], ['action' => 'take', 'id' => (string)$free]), '"success":true') && (int)row($free)['assigned_to'] === $AG1);
ok('Take it refused without a valid token', !str_contains(sa($A, [], ['action' => 'take', 'id' => (string)$free], ['csrf' => false]), '"success":true'));
ok('Take it refused when signed out', !str_contains(sa($A, [], ['action' => 'take', 'id' => (string)$free], ['auth' => false]), '"success":true'));
clearMails();
ok('Send again works through the endpoint', str_contains(sa($A, [], ['action' => 'retry_mail', 'id' => (string)$f]), '"success":true') && count(mails()) === 3 && supportMailStates([$f])[$f]['status'] === 'sent');

echo "\n--- $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
