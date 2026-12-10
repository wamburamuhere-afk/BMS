<?php
/**
 * scripts/sms_check.php — check the platform SMS path without sending anything (sms_plan.md A14).
 * ------------------------------------------------------------------------------------------------
 *   php scripts/sms_check.php --to=2557XXXXXXXX               # the platform account
 *   php scripts/sms_check.php --tenant=ID --to=2557XXXXXXXX   # ... and one company
 *
 * Checks the server file (exists, readable, not readable by everyone, token present — never printed), the mode, a
 * refused token, the NextSMS balance (a read), the company (registry row, status, database, SMS switch, balance),
 * then hands one message to NextSMS's TEST address: same answer as a real send, nothing sent, stored or charged —
 * whatever the mode says. Exit 0 when every check passes. CLI only.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit("Not found\n"); }

$tenantId = null; $to = '';
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--tenant=(\d+)$/', $a, $m)) $tenantId = (int)$m[1];
    elseif (preg_match('/^--to=(.+)$/', $a, $m)) $to = trim($m[1]);
    elseif ($a === '--help' || $a === '-h') { echo "Usage: php scripts/sms_check.php [--tenant=ID] --to=2557XXXXXXXX\n"; exit(0); }
    else { fwrite(STDERR, "Unknown option: $a\n"); exit(2); }
}

// A company check runs AS that company (its own database), exactly as the SMS worker does.
if ($tenantId !== null) putenv('BMS_TENANT_ID=' . $tenantId);

require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/sms.php';
require_once __DIR__ . '/../core/sms_platform.php';

$problems = 0;
$line = static function (bool $ok, string $what, string $detail = '') use (&$problems): void {
    if (!$ok) $problems++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . ($detail !== '' ? "  - $detail" : '') . "\n";
};

echo "Platform SMS check (" . date('Y-m-d H:i') . ")\n\n";

// 1. The server file
$acc = smsPlatformAccount();
echo "Account file: {$acc['file']}\n";
$line(is_file($acc['file']), 'the file exists');
$line($acc['readable'], 'PHP can read it');
if ($acc['readable'] && DIRECTORY_SEPARATOR === '/') {
    $perm = fileperms($acc['file']) & 0777;
    $line(($perm & 0007) === 0, 'other users cannot read it', sprintf('mode %04o; expected 0640, owner root, group the web user', $perm));
}
$line(smsPlatformConfigured(), 'a token is set', smsPlatformConfigured() ? 'fingerprint ' . smsPlatformTokenFingerprint() : 'none');
echo '  info  mode: ' . $acc['mode'] . ($acc['mode'] === 'live' ? ' (real SMS are sent and charged)' : ' (NextSMS test addresses: nothing is sent)') . "\n";
echo '  info  reference prefix: BMS.' . smsPlatformRefPrefix() . ".<company>.<message>\n";
$blocked = smsPlatformTokenBlocked();
$line($blocked === null, 'NextSMS has not refused this token', (string)$blocked);

// 2. The balance
if (smsPlatformConfigured() && $blocked === null) {
    $b = smsPlatformBalance();
    $line($b['error'] === null, 'the NextSMS balance can be read',
          $b['error'] ?? ('TZS ' . number_format((float)$b['amount'], 2) . ($b['display'] !== '' ? " ({$b['display']})" : '')));
    if ($b['error'] === null && $b['amount'] !== null && $b['amount'] < $acc['low_balance']) {
        echo '  warn  the balance is below the alert level (TZS ' . number_format($acc['low_balance']) . ")\n";
    }
}

// 3. The company
$sender = BMS_SMS_DEFAULT_SENDER;
if ($tenantId !== null) {
    echo "\nCompany #$tenantId\n";
    $t = function_exists('bmsCurrentTenant') ? bmsCurrentTenant() : null;   // roots.php halted already if it is not reachable
    $line($t !== null && (int)$t['id'] === $tenantId, 'it exists and its database answers',
          $t ? ($t['subdomain'] . ', status ' . $t['status']) : 'not resolved');
    if ($t) $line(in_array($t['status'], ['active', 'trial'], true), 'it may work today', 'status ' . $t['status']);
    if ($t && smsWalletLoaded()) {
        $a = smsWalletAccount($tenantId);
        echo '  info  SMS switched ' . ((int)$a['enabled'] === 1 ? 'ON' : 'OFF') . ', balance ' . smsWalletBalance($tenantId)
           . ' SMS, sender ' . (trim((string)$a['sender_name']) !== '' ? $a['sender_name'] : BMS_SMS_DEFAULT_SENDER . ' + company name') . "\n";
        $sender = trim((string)$a['sender_name']) !== '' ? (string)$a['sender_name'] : BMS_SMS_DEFAULT_SENDER;
    }
}

// 4. A test send (always the TEST address)
if ($to === '') {
    echo "\n  info  no --to number given: no test message handed over\n";
} else {
    echo "\nTest message (NextSMS test address - nothing is sent or charged)\n";
    $msisdn = smsNormalizeMsisdn($to);
    $line($msisdn !== '', 'the number is valid', $msisdn !== '' ? '+' . $msisdn : $to);
    if ($msisdn !== '' && smsPlatformConfigured() && $blocked === null) {
        $text = 'BMS SMS check: the path works. (Test address - this message is not delivered.)';
        $r = nextsmsSendSingle(smsPlatformAccount()['token'], $sender, [$msisdn], $text, smsPlatformReference((int)($tenantId ?? 0), 0), true);
        smsPlatformAfterCall($r['http']);
        $one = $r['results'][$msisdn] ?? null;
        $line($r['error'] === null && $one !== null && $one['ok'], 'NextSMS accepted it',
              $r['error'] ?? ($one ? ($one['ok'] ? $one['status'] . ', ' . ($one['parts'] ?? '?') . ' part(s)' : $one['reason']) : 'no result'));
    }
}

echo "\n" . ($problems === 0 ? 'Every check passed.' : "$problems check(s) failed.") . "\n";
exit($problems === 0 ? 0 : 1);
