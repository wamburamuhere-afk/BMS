<?php
/**
 * actions/superadmin_sms.php — Platform Administration → SMS (sms_plan.md phase 3).
 * set_enabled · update_account · give · reverse · ledger · decide_request · save_settings · provider_topup ·
 * allocate (allocate SMS to BMS / return them to NextSMS) · refresh_balance. Control database only. Guard order mirrors actions/superadmin_ai.php.
 * Never echoes the NextSMS token (it is not readable from here anyway: only a fingerprint).
 */
require_once __DIR__ . '/../core/tenant_admin.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../core/sms_admin.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

assertSuperadminHost();
superadminSessionReady();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => t('Method not allowed.')]);
    exit;
}

$me = currentSuperadmin();
if ($me === null) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => t('Your session has ended. Please sign in again.')]);
    exit;
}

csrf_check();

$action = (string)($_POST['action'] ?? '');
$by = 'superadmin:' . (string)($me['email'] ?? $me['id']);

function smsActOut(bool $ok, string $message, array $extra = [], int $code = 0): void
{
    if (!$ok) http_response_code($code ?: 422);
    echo json_encode(['success' => $ok, 'message' => $message] + $extra);
    exit;
}

/** A company id from POST that exists and is not deleted; [id, subdomain]. 0 allowed only when $reserveOk. */
function smsActTenant(bool $reserveOk = false): array
{
    $raw = (string)($_POST['tenant_id'] ?? '');
    if (!ctype_digit($raw)) smsActOut(false, t('Company not found.'));
    $id = (int)$raw;
    if ($id === 0) {
        if ($reserveOk) return [0, null];
        smsActOut(false, t('Company not found.'));
    }
    $st = getControlPdo()->prepare("SELECT subdomain FROM tenants WHERE id = ? AND status <> 'deleted'");
    $st->execute([$id]);
    $sub = $st->fetchColumn();
    if ($sub === false) smsActOut(false, t('Company not found.'));
    return [$id, (string)$sub];
}

try {
    switch ($action) {
        case 'set_enabled':
            [$tid, $sub] = smsActTenant();
            $on = (string)($_POST['enabled'] ?? '') === '1';
            smsWalletSetEnabled($tid, $on);
            logTenantAdminAction($tid, $sub, 'sms_enabled', 'SMS switched ' . ($on ? 'on' : 'off'));
            smsActOut(true, $on ? t('SMS switched on for this company.') : t('SMS switched off for this company. Queued messages wait until it is on again.'));

        case 'update_account':
            [$tid, $sub] = smsActTenant();
            $in = [];
            foreach (['sender_name', 'price', 'low_threshold'] as $k) if (array_key_exists($k, $_POST)) $in[$k] = (string)$_POST[$k];
            if (array_key_exists('low_threshold', $in) && !ctype_digit($in['low_threshold'])) smsActOut(false, t('Low level: 0 to 1,000,000 SMS.'));
            $in['essential_fallback'] = (string)($_POST['essential_fallback'] ?? '') === '1';
            $r = smsWalletUpdateAccount($tid, $in);
            if (!$r['ok']) smsActOut(false, $r['message']);
            $a = smsWalletAccount($tid);
            logTenantAdminAction($tid, $sub, 'sms_account', sprintf('SMS settings: sender %s, price %.2f, low level %d, reserve fallback %s',
                $a['sender_name'] ?: 'BJP TECH', (float)$a['price'], (int)$a['low_threshold'], (int)$a['essential_fallback'] ? 'on' : 'off'));
            smsActOut(true, t('SMS settings for this company saved.'));

        case 'give':
            [$tid, $sub] = smsActTenant(true);
            $parts = (string)($_POST['parts'] ?? '');
            if (!ctype_digit($parts)) smsActOut(false, t('SMS to give: a whole number from 1 to 1,000,000.'));
            $free = (string)($_POST['free'] ?? '') === '1';
            $priceRaw = trim((string)($_POST['price'] ?? ''));
            if ($priceRaw !== '' && !is_numeric($priceRaw)) smsActOut(false, t('Price must be a number.'));
            $r = smsWalletGive($tid, (int)$parts, (string)($_POST['reference'] ?? ''), (string)($_POST['note'] ?? ''), $by,
                               $priceRaw === '' ? null : (float)$priceRaw, $free);
            if (!$r['ok']) smsActOut(false, $r['message']);
            logTenantAdminAction($tid ?: null, $sub, 'sms_give', sprintf('%s %d SMS%s (ledger #%d)', $tid ? 'Gave' : 'Funded the reserve with',
                (int)$parts, $free ? ' free' : ', reference ' . trim((string)$_POST['reference']), (int)$r['ledger_id']));
            smsActOut(true, $r['message'], ['balance' => smsWalletBalance($tid)]);

        case 'reverse':
            $lid = (string)($_POST['ledger_id'] ?? '');
            if (!ctype_digit($lid)) smsActOut(false, t('That is not a credit line.'));
            $st = getControlPdo()->prepare('SELECT l.tenant_id, t.subdomain FROM sms_ledger l LEFT JOIN tenants t ON t.id = l.tenant_id WHERE l.id = ?');
            $st->execute([(int)$lid]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            $r = smsWalletReverse((int)$lid, (string)($_POST['reason'] ?? ''), $by);
            if (!$r['ok']) smsActOut(false, $r['message']);
            logTenantAdminAction($row && (int)$row['tenant_id'] ? (int)$row['tenant_id'] : null, $row['subdomain'] ?? null, 'sms_reverse',
                'Reversed SMS credit #' . (int)$lid . ': ' . mb_substr(trim((string)$_POST['reason']), 0, 200));
            smsActOut(true, $r['message'], ['balance' => smsWalletBalance((int)($row['tenant_id'] ?? 0))]);

        case 'ledger':
            [$tid] = smsActTenant(true);
            smsActOut(true, '', ['balance' => smsWalletBalance($tid), 'lines' => smsAdminCompanyLedger($tid, 200)]);

        case 'decide_request':
            $rid = (string)($_POST['request_id'] ?? '');
            $dec = (string)($_POST['decision'] ?? '');
            if (!ctype_digit($rid) || !in_array($dec, ['approve', 'decline'], true)) smsActOut(false, t('Request not found.'));
            $r = smsRequestDecide((int)$rid, $dec === 'approve', [
                'parts' => (string)($_POST['parts'] ?? ''), 'reference' => (string)($_POST['reference'] ?? ''),
                'free' => (string)($_POST['free'] ?? '') === '1', 'note' => (string)($_POST['note'] ?? ''),
                'price' => (string)($_POST['price'] ?? ''), 'sender_name' => (string)($_POST['sender_name'] ?? ''),
            ], (int)$me['id'], $by);
            if (!$r['ok']) smsActOut(false, $r['message']);
            $st = getControlPdo()->prepare('SELECT r.tenant_id, r.request_type, t.subdomain FROM sms_requests r LEFT JOIN tenants t ON t.id = r.tenant_id WHERE r.id = ?');
            $st->execute([(int)$rid]);
            $q = $st->fetch(PDO::FETCH_ASSOC);
            logTenantAdminAction((int)$q['tenant_id'], $q['subdomain'], 'sms_request', ucfirst($dec) . 'd SMS ' . $q['request_type'] . ' request #' . (int)$rid);
            smsActOut(true, $r['message']);

        case 'save_settings':
            $keys = array_keys(smsWalletSettingDefaults());
            $r = smsAdminSaveSettings(array_intersect_key($_POST, array_flip($keys)));
            if (!$r['ok']) smsActOut(false, $r['message']);
            $parts = [];
            foreach ($keys as $k) $parts[] = $k . '=' . smsWalletSetting($k);
            logTenantAdminAction(null, null, 'sms_settings', 'Platform SMS settings: ' . implode(', ', $parts));
            smsActOut(true, $r['message']);

        case 'save_notices':
            require_once __DIR__ . '/../core/sms_notices.php';
            $r = smsNoticeSaveSettings([
                'notices' => (array)($_POST['notices'] ?? []),
                'sms_notice_subscription_days' => (array)($_POST['sms_notice_subscription_days'] ?? []),
                'sms_notice_lang' => (string)($_POST['sms_notice_lang'] ?? 'sw'),
            ]);
            if (!$r['ok']) smsActOut(false, $r['message']);
            $on = array_filter(array_keys(smsNoticeCatalogue()), 'smsNoticeOn');
            logTenantAdminAction(null, null, 'sms_notices', 'Owner SMS notices on: ' . ($on ? implode(', ', $on) : 'none')
                . '; days ' . smsNoticeSetting('sms_notice_subscription_days') . '; ' . smsNoticeSetting('sms_notice_lang'));
            smsActOut(true, $r['message']);

        case 'provider_topup':
            $amt = trim((string)($_POST['amount'] ?? ''));
            if (!is_numeric($amt)) smsActOut(false, t('Amount: more than 0.'));
            $r = smsWalletRecordProviderTopup((float)$amt, (string)($_POST['reference'] ?? ''), (string)($_POST['note'] ?? ''), $by);
            if (!$r['ok']) smsActOut(false, $r['message']);
            logTenantAdminAction(null, null, 'sms_provider_topup', sprintf('NextSMS top-up TZS %.2f, receipt %s', (float)$amt, trim((string)$_POST['reference'])));
            smsActOut(true, $r['message']);

        case 'allocate':
            $kind = (string)($_POST['type'] ?? '');
            $rawParts = trim((string)($_POST['parts'] ?? ''));
            if (!ctype_digit($rawParts)) smsActOut(false, t('SMS: a whole number from 1 to 10,000,000.'));
            $r = smsAllocationRecord($kind, (int)$rawParts, (string)($_POST['reference'] ?? ''), (string)($_POST['note'] ?? ''), $by);
            if (!$r['ok']) smsActOut(false, $r['message']);
            logTenantAdminAction(null, null, 'sms_allocation', ($kind === 'allocate' ? 'Allocated ' : 'Returned ') . (int)$rawParts
                . ' SMS ' . ($kind === 'allocate' ? 'to BMS' : 'to NextSMS') . ' (allocation #' . (int)$r['id'] . ')');
            smsActOut(true, $r['message']);

        case 'refresh_balance':
            if (!smsPlatformConfigured()) smsActOut(false, t('NextSMS is not set up on this server (the server file is missing).'));
            $b = smsProviderBalanceCached(0, true);
            if ($b === null) smsActOut(false, t('NextSMS did not answer. Try again in a moment.'));
            $s = smsWalletFreeStock($b);
            $msg = sprintf(t('NextSMS holds TZS %s (%s SMS). BMS has %s SMS left (%s free to give). Not allocated to BMS: %s SMS.'),
                number_format($b, 2), number_format((int)$s['provider_parts']), number_format(max(0, $s['bms_remaining'])),
                number_format(max(0, $s['free'])), number_format(max(0, (int)$s['outside'])));
            if ($s['short'] > 0) $msg .= ' ' . sprintf(t('NextSMS is short by %s SMS: top it up.'), number_format($s['short']));
            smsActOut(true, $msg, ['balance' => $b, 'stock' => $s]);

        default:
            smsActOut(false, t('Unknown action.'), [], 400);
    }
} catch (Throwable $e) {
    error_log('superadmin_sms: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => t('The change could not be saved.')]);
}
