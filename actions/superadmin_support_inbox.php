<?php
require_once __DIR__ . '/../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * actions/superadmin_support_inbox.php — BJP agent actions on support requests
 * (support_center_plan.md, Phase 5). Control database only.
 * Guard order mirrors actions/superadmin_platform_settings.php: host, session, POST, CSRF.
 *
 * Actions: reply · assign · take · retry_mail · set_status · set_priority · save_canned · set_canned_active
 */
require_once __DIR__ . '/../core/tenant_admin.php';
require_once __DIR__ . '/../core/support_inbox.php';
require_once __DIR__ . '/../core/support_notify.php';
require_once __DIR__ . '/../helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

assertSuperadminHost();
superadminSessionReady();

function si_out(int $code, array $body): void { http_response_code($code); echo json_encode($body); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') si_out(405, ['success' => false, 'message' => t('Method not allowed.')]);
$me = currentSuperadmin();
if ($me === null) si_out(401, ['success' => false, 'message' => t('Your session has ended. Please sign in again.')]);
csrf_check();

$id = ctype_digit((string)($_POST['id'] ?? '')) ? (int)$_POST['id'] : 0;
$agent = ['id' => (int)$me['id'], 'name' => (string)($me['name'] ?? t('BJP Support'))];
$res = fn(array $r, string $okMsg) => $r['ok'] ? si_out(200, ['success' => true, 'message' => $okMsg] + array_diff_key($r, ['ok' => 1, 'error' => 1]))
                                               : si_out(422, ['success' => false, 'message' => $r['error']]);

try {
    switch ((string)($_POST['action'] ?? '')) {
        case 'reply': {
            $up = supportValidateUploads($_FILES['attachments'] ?? null);
            if (!$up['ok']) si_out(422, ['success' => false, 'message' => $up['error']]);
            $internal = (string)($_POST['internal'] ?? '0') === '1';
            $after = (string)($_POST['after'] ?? 'waiting_on_customer');
            $body = trim((string)($_POST['body'] ?? ''));
            $r = supportInboxReply($id, $agent, $body, $internal, $up['files'], $after);
            if (!$r['ok']) $res($r, '');
            logTenantAdminAction(null, null, 'support_reply', ($internal ? 'Internal note on' : 'Replied to') . " support request #{$id}");
            if ($internal) si_out(200, ['success' => true, 'message' => t('Note saved.')]);
            // Internal notes never notify the company; public replies do (after the response is sent).
            supportRespondThenRun(['success' => true, 'message' => t('Reply sent.')],
                fn() => supportOnAgentUpdate($id, 'reply', ($body !== '' ? $body : '(attachment)')
                    . ($after === 'resolved' ? "\n\n(Marked as resolved.)" : '')));
        }
        case 'assign': {
            $aid = ctype_digit((string)($_POST['agent_id'] ?? '')) ? (int)$_POST['agent_id'] : null;
            $r = supportInboxAssign($id, $aid);
            if ($r['ok']) logTenantAdminAction(null, null, 'support_assign', "Support request #{$id} assigned to " . ($aid ?? 'nobody'));
            $res($r, 'Assignment saved.');
        }
        case 'take': {
            $r = supportInboxTake($id, $agent['id']);
            if ($r['ok']) logTenantAdminAction(null, null, 'support_assign', "Took support request #{$id}");
            $res($r, t('This request is now yours.'));
        }
        case 'retry_mail': {
            if (!supportInboxGet($id)) si_out(422, ['success' => false, 'message' => t('That request does not exist or is not with BJP.')]);
            if (!supportMailConfigured() && !defined('SUPPORT_MAIL_CAPTURE_FILE')) si_out(422, ['success' => false, 'message' => t('Email (SMTP) is not set up in Settings.')]);
            $n = supportMailRetry($id);
            logTenantAdminAction(null, null, 'support_mail_retry', "Emails of support request #{$id} sent again: {$n['sent']} sent, {$n['failed']} failed");
            if ($n['failed'] > 0) si_out(422, ['success' => false, 'message' => t('The mail server did not accept the message. Check the email settings.')]);
            si_out(200, ['success' => true, 'message' => t('Sent.')]);
        }
        case 'set_status': {
            $status = (string)($_POST['status'] ?? '');
            $before = supportInboxGet($id);
            $r = supportInboxSetStatus($id, $status, $agent);
            if (!$r['ok']) $res($r, '');
            logTenantAdminAction(null, null, 'support_status', "Support request #{$id} → {$status}");
            if ($before && $before['status'] !== $status && in_array($status, ['resolved', 'closed'], true)) {
                supportRespondThenRun(['success' => true, 'message' => t('Status saved.')], fn() => supportOnAgentUpdate($id, $status));
            }
            si_out(200, ['success' => true, 'message' => t('Status saved.')]);
        }
        case 'set_priority': {
            $r = supportInboxSetPriority($id, (string)($_POST['priority'] ?? ''));
            if ($r['ok']) logTenantAdminAction(null, null, 'support_priority', "Support request #{$id} priority " . (string)$_POST['priority']);
            $res($r, 'Priority saved.');
        }
        case 'save_canned': {
            $r = supportCannedSave($_POST, $id ?: null, $agent['id']);
            if ($r['ok']) logTenantAdminAction(null, null, 'support_canned', ($id ? 'Updated' : 'Created') . ' saved reply #' . $r['id']);
            $res($r, 'Saved reply saved.');
        }
        case 'set_canned_active': {
            $active = (string)($_POST['active'] ?? '') === '1';
            if (!$id || !supportCannedSetActive($id, $active)) si_out(404, ['success' => false, 'message' => t('That saved reply no longer exists.')]);
            logTenantAdminAction(null, null, 'support_canned', "Saved reply #{$id} " . ($active ? 'in use' : 'retired'));
            si_out(200, ['success' => true, 'message' => $active ? t('Saved reply in use again.') : t('Saved reply retired.')]);
        }
        case 'save_notice': {
            require_once __DIR__ . '/../core/support_notices.php';
            $r = supportValidateNotice($_POST, getControlPdo());
            if (!$r['ok']) si_out(422, ['success' => false, 'message' => reset($r['errors']), 'errors' => $r['errors']]);
            if ($id) { $chk = getControlPdo()->prepare('SELECT 1 FROM support_notices WHERE id = ?'); $chk->execute([$id]); if (!$chk->fetchColumn()) si_out(404, ['success' => false, 'message' => t('That notice no longer exists.')]); }
            $nid = supportNoticeSave($r['values'], $id ?: null, $agent['id']);
            logTenantAdminAction(null, null, 'support_notice', ($id ? 'Updated' : 'Created') . " platform notice #{$nid}");
            si_out(200, ['success' => true, 'id' => $nid, 'message' => t('Notice saved.')]);
        }
        case 'end_notice': {
            require_once __DIR__ . '/../core/support_notices.php';
            if (!$id || !supportNoticeEnd($id)) si_out(404, ['success' => false, 'message' => t('That notice no longer exists.')]);
            logTenantAdminAction(null, null, 'support_notice', "Ended platform notice #{$id}");
            si_out(200, ['success' => true, 'message' => t('Notice ended.')]);
        }
        default:
            si_out(400, ['success' => false, 'message' => t('Unknown action.')]);
    }
} catch (Throwable $e) {
    error_log('superadmin_support_inbox: ' . $e->getMessage());
    si_out(500, ['success' => false, 'message' => t('Something went wrong. Please try again.')]);
}
