<?php
/**
 * api/sms/company.php — the company SMS page (sms_plan.md phase 5).
 *
 * GET  action=search_customers&q=      Select2 customer search (project scope), with phone and opt-out.
 * POST action=preview                 text as sent (prefix included), parts, cost.
 * POST action=send                    one SMS to a number or a customer, sent now.          right: create sms_alerts
 * POST action=bulk_preview|bulk_send|bulk_cancel   bulk SMS (core/sms_bulk.php).            right: create sms_alerts
 * POST action=request_topup|request_sender|cancel_request   requests to the provider.     right: edit sms_alerts
 * POST action=save_settings|save_template|reset_template|set_opt_out                      right: edit sms_alerts
 *
 * Signed-in user + permission + CSRF on every POST. The balance is never changed here.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/sms_company.php';

function smsApiOut(bool $ok, string $message, array $extra = [], int $code = 0): void
{
    if (!$ok) http_response_code($code ?: 422);
    echo json_encode(['success' => $ok, 'message' => $message] + $extra);
    exit;
}

if (!isAuthenticated()) smsApiOut(false, t('Your session has ended. Please sign in again.'), [], 401);
if (!canView('sms_alerts')) smsApiOut(false, t('You do not have permission to use SMS.'), [], 403);
global $pdo;
$uid = (int)($_SESSION['user_id'] ?? 0);
$action = (string)($_REQUEST['action'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($action !== 'search_customers') smsApiOut(false, t('Unknown action.'), [], 400);
    $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 60);
    $sql = "SELECT c.customer_id, c.customer_name, COALESCE(NULLIF(c.mobile, ''), c.phone) AS phone, c.sms_opt_out
              FROM customers c WHERE c.status <> 'deleted'" . scopeFilterSqlNullable('project', 'c');
    $args = [];
    if ($q !== '') { $sql .= ' AND (c.customer_name LIKE ? OR c.phone LIKE ? OR c.mobile LIKE ?)'; $args = ["%$q%", "%$q%", "%$q%"]; }
    $st = $pdo->prepare($sql . ' ORDER BY c.customer_name LIMIT 30');
    $st->execute($args);
    $results = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $results[] = ['id' => (int)$r['customer_id'], 'text' => $r['customer_name'] . ($r['phone'] ? ' — ' . $r['phone'] : ''),
                      'phone' => (string)$r['phone'], 'opt_out' => (int)$r['sms_opt_out'] === 1];
    }
    echo json_encode(['results' => $results]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') smsApiOut(false, t('Method not allowed.'), [], 405);
csrf_check();
// Smart POS: SMS setup is admin only (Settings → Admin → SMS Settings, core/sms_nav.php), never granted to a role.
// Smart BMS: anyone with the edit right on SMS, as before.
require_once ROOT_DIR . '/core/pos_nav.php';
$needEdit = static function () {
    $ok = posSimpleModeEnabled() ? isAdmin() : canEdit('sms_alerts');
    if (!$ok) smsApiOut(false, t('Only someone allowed to change SMS settings can do this.'), [], 403);
};
$tid = smsCurrentTenantId();

try {
    switch ($action) {
        case 'preview':
            $body = (string)($_POST['body'] ?? '');
            smsApiOut(true, '', smsCompanyPreview($body, $tid));

        case 'send':
            if (!canCreate('sms_alerts')) smsApiOut(false, t('You do not have permission to send SMS.'), [], 403);
            $body = trim((string)($_POST['body'] ?? ''));
            $to = trim((string)($_POST['to'] ?? ''));
            $cid = ctype_digit((string)($_POST['customer_id'] ?? '')) ? (int)$_POST['customer_id'] : 0;
            if ($cid) {
                $st = $pdo->prepare("SELECT c.customer_id, COALESCE(NULLIF(c.mobile, ''), c.phone) AS phone, c.sms_opt_out FROM customers c
                                      WHERE c.customer_id = ? AND c.status <> 'deleted'" . scopeFilterSqlNullable('project', 'c'));
                $st->execute([$cid]);
                $c = $st->fetch(PDO::FETCH_ASSOC);
                if (!$c) smsApiOut(false, t('Customer not found.'));
                if ((int)$c['sms_opt_out'] === 1) smsApiOut(false, t('This customer asked not to receive SMS.'));
                if ($to === '') $to = (string)$c['phone'];
            }
            if (smsNormalizeMsisdn($to) === '') smsApiOut(false, t('Enter a valid Tanzanian phone number (for example 0712 345 678).'));
            if ($body === '') smsApiOut(false, t('Write the message first.'));
            $pv = smsCompanyPreview($body, $tid);
            if ($pv['too_long']) smsApiOut(false, t('The message is too long (more than 10 SMS). Shorten it.'));
            // A double click within the same minute sends once.
            $key = 'manual:' . $uid . ':' . md5(smsNormalizeMsisdn($to) . '|' . $body) . ':' . date('YmdHi');
            $ok = sendSms($pdo, $to, $body, ['context_type' => 'manual', 'customer_id' => $cid ?: null, 'created_by' => $uid,
                                             'warehouse_id' => (int)($_SESSION['warehouse_id'] ?? 0) ?: null, 'dedupe_key' => $key]);
            if (!$ok) smsApiOut(false, sms_last_error() ?: t('The SMS could not be sent.'));
            logActivity($pdo, $uid, 'Sent SMS', 'To ' . smsMaskNumber(smsNormalizeMsisdn($to)) . ', ' . $pv['parts'] . ' SMS');
            smsApiOut(true, t('SMS sent.'), ['parts' => $pv['parts'], 'balance' => $tid ? smsWalletBalance($tid) : 0]);

        case 'bulk_preview':
        case 'bulk_send':
        case 'bulk_cancel':
            if (!canCreate('sms_alerts')) smsApiOut(false, t('You do not have permission to send SMS.'), [], 403);
            require_once __DIR__ . '/../../core/sms_bulk.php';
            if ($action === 'bulk_cancel') {
                $r = smsBulkCancel($pdo, (string)($_POST['batch'] ?? ''), $uid);
                if ($r['ok']) logActivity($pdo, $uid, 'Cancelled bulk SMS', 'Batch ' . (string)$_POST['batch'] . ': ' . $r['cancelled'] . ' SMS');
                smsApiOut($r['ok'], $r['message']);
            }
            $in = [];
            foreach (['who', 'warehouse_id', 'group_id', 'bought_days', 'min_days', 'max_days', 'body', 'when', 'send_at', 'campaign_id', 'expect_parts'] as $k) {
                $in[$k] = is_string($_POST[$k] ?? null) ? (string)$_POST[$k] : '';
            }
            $in['customer_ids'] = is_array($_POST['customer_ids'] ?? null) ? $_POST['customer_ids'] : [];
            if ($action === 'bulk_preview') {
                $pv = smsBulkPreview($pdo, $in);
                if ($pv['error'] !== null) smsApiOut(false, $pv['error']);
                unset($pv['targets']);   // texts with numbers stay on the server
                smsApiOut(true, '', ['preview' => $pv]);
            }
            $r = smsBulkCreate($pdo, $in, $uid);
            if ($r['ok']) logActivity($pdo, $uid, 'Sent bulk SMS', $r['queued'] . ' SMS, batch ' . $r['batch'] . ($in['when'] === 'later' ? ', scheduled ' . $in['send_at'] : ''));
            smsApiOut($r['ok'], $r['message'], ['queued' => $r['queued'], 'batch' => $r['batch']]);

        case 'request_topup':
            $needEdit();
            if (!$tid) smsApiOut(false, t('SMS is available only to companies registered on the platform.'));
            $qty = (string)($_POST['quantity'] ?? '');
            if (!ctype_digit($qty)) smsApiOut(false, t('How many SMS: a whole number from 1 to 1,000,000.'));
            $r = smsRequestCreate($tid, 'topup', (int)$qty, null, (string)($_POST['note'] ?? ''), $uid, trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')));
            if ($r['ok']) logActivity($pdo, $uid, 'Requested SMS', "$qty SMS");
            smsApiOut($r['ok'], $r['ok'] ? t('Request sent. Your provider will answer it.') : $r['message']);

        case 'request_sender':
            $needEdit();
            if (!$tid) smsApiOut(false, t('SMS is available only to companies registered on the platform.'));
            $r = smsRequestCreate($tid, 'sender', null, (string)($_POST['sender_name'] ?? ''), (string)($_POST['note'] ?? ''), $uid, trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')));
            if ($r['ok']) logActivity($pdo, $uid, 'Requested SMS sender name', (string)$_POST['sender_name']);
            smsApiOut($r['ok'], $r['ok'] ? t('Request sent. Your provider will register the name with NextSMS and answer it.') : $r['message']);

        case 'cancel_request':
            $needEdit();
            $id = (string)($_POST['request_id'] ?? '');
            if (!$tid || !ctype_digit($id)) smsApiOut(false, t('Request not found.'));
            $r = smsRequestCancel($tid, (int)$id);
            smsApiOut($r['ok'], $r['ok'] ? t('Request withdrawn.') : t('That request is no longer waiting.'));

        case 'save_settings':
            $needEdit();
            // Check everything first: a refused save must change nothing.
            $events = is_array($_POST['events'] ?? null) ? array_map('strval', $_POST['events']) : [];
            $lang = (string)($_POST['lang'] ?? '');
            if (!in_array($lang, ['en', 'sw'], true)) smsApiOut(false, t('Choose the language of customer messages.'));
            $days = trim((string)($_POST['reminder_days'] ?? '7'));
            $daysMsg = t('Reminder days: up to five numbers from 1 to 365, separated by commas (for example 7, 14, 30).');
            if (!preg_match('/^\d{1,3}(\s*,\s*\d{1,3}){0,4}$/', $days)) smsApiOut(false, $daysMsg);
            foreach (array_map('intval', explode(',', $days)) as $d) if ($d < 1 || $d > 365) smsApiOut(false, $daysMsg);
            $on = [];
            $pdo->beginTransaction();
            foreach (smsEventsForCompany() as $key => $e) {
                if (!empty($e['manual'])) continue;
                $flag = in_array($key, $events, true);
                if ($flag) $on[] = $key;
                smsSettingPut($pdo, "sms_event_$key", $flag ? '1' : '0');
            }
            smsSettingPut($pdo, 'sms_event_staff_alerts', !empty($_POST['staff_alerts']) ? '1' : '0');
            smsSettingPut($pdo, 'sms_lang', $lang);
            smsSettingPut($pdo, 'sms_credit_reminder_days', implode(',', smsReminderDaysParse($days)));
            $pdo->commit();
            logActivity($pdo, $uid, 'Updated SMS settings', 'Events on: ' . (implode(', ', $on) ?: 'none') . '; language ' . $lang);
            smsApiOut(true, t('SMS settings saved.'));

        case 'save_template':
        case 'reset_template':
            $needEdit();
            $event = (string)($_POST['event'] ?? '');
            $lang = (string)($_POST['lang'] ?? '');
            if (!isset(smsEventsForCompany()[$event]) || !in_array($lang, ['en', 'sw'], true)) smsApiOut(false, t('Unknown message.'));
            if ($action === 'reset_template') {
                $pdo->prepare('DELETE FROM system_settings WHERE setting_key = ?')->execute(["sms_tpl_{$event}_{$lang}"]);
                smsApiOut(true, t('The standard text is back.'), ['text' => smsEventTemplate($pdo, $event, $lang)]);
            }
            $text = trim((string)($_POST['text'] ?? ''));
            if ($why = smsValidateTemplate($event, $text)) smsApiOut(false, t($why));
            smsSettingPut($pdo, "sms_tpl_{$event}_{$lang}", $text);
            logActivity($pdo, $uid, 'Updated SMS text', "$event ($lang)");
            smsApiOut(true, t('Message text saved.'));

        case 'set_opt_out':
            $needEdit();
            $cid = (string)($_POST['customer_id'] ?? '');
            if (!ctype_digit($cid)) smsApiOut(false, t('Customer not found.'));
            $st = $pdo->prepare("UPDATE customers c SET c.sms_opt_out = ? WHERE c.customer_id = ? AND c.status <> 'deleted'" . scopeFilterSqlNullable('project', 'c'));
            $on = !empty($_POST['opt_out']);
            $st->execute([$on ? 1 : 0, (int)$cid]);
            $ex = $pdo->prepare("SELECT COUNT(*) FROM customers c WHERE c.customer_id = ? AND c.status <> 'deleted'" . scopeFilterSqlNullable('project', 'c'));
            $ex->execute([(int)$cid]);
            if (!(int)$ex->fetchColumn()) smsApiOut(false, t('Customer not found.'));
            logActivity($pdo, $uid, $on ? 'Customer opted out of SMS' : 'Customer opted back in to SMS', "Customer #$cid");
            smsApiOut(true, $on ? t('This customer will not get SMS.') : t('This customer can get SMS again.'));

        default:
            smsApiOut(false, t('Unknown action.'), [], 400);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('api/sms/company: ' . $e->getMessage());
    smsApiOut(false, t('Something went wrong. Try again.'), [], 500);
}
