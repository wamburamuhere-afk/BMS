<?php
/**
 * core/support_mail.php — support emails that go through BJP's platform mail account:
 * each one is recorded (support_mail_log), so a failure is visible on the request and is
 * tried again, instead of only reaching the server log.
 *
 * Fail-safe: a missing log table or a mail problem never breaks the request or reply.
 * Tests define SUPPORT_MAIL_CAPTURE_FILE (records instead of sending) and may set
 * $GLOBALS['SUPPORT_MAIL_TEST_ERROR'] to imitate a failing mail server.
 */

require_once __DIR__ . '/support.php';

const SUPPORT_MAIL_RETRY_DAYS = 3;
const SUPPORT_MAIL_KINDS = ['new' => 'New request', 'forwarded' => 'Forwarded request', 'company_reply' => 'Company replied',
    'overdue' => 'Overdue reminder', 'auto_reply' => 'Request received', 'reply' => 'Our reply', 'resolved' => 'Resolved', 'closed' => 'Closed'];

if (!function_exists('supportMailConfigured')) {
    /** Is BJP's platform mail account set up (Superadmin › Settings)? */
    function supportMailConfigured(): bool
    {
        try { return (bool)platformMailerOpts()['configured']; } catch (Throwable $e) { return false; }
    }
}

if (!function_exists('supportMailDeliver')) {
    /** Send through the platform account as "<platform> Support". @return string|null null = sent, else the reason. */
    function supportMailDeliver(string $to, string $subject, string $html): ?string
    {
        if (defined('SUPPORT_MAIL_CAPTURE_FILE')) {
            if (!empty($GLOBALS['SUPPORT_MAIL_TEST_ERROR'])) return (string)$GLOBALS['SUPPORT_MAIL_TEST_ERROR'];
            $line = json_encode(['to' => $to, 'subject' => $subject, 'html' => $html, 'platform' => true]) . "\n";
            return file_put_contents(SUPPORT_MAIL_CAPTURE_FILE, $line, FILE_APPEND) ? null : 'Could not write the capture file.';
        }
        try {
            require_once __DIR__ . '/mailer.php';
            $m = platformMailerOpts();
            if (!$m['configured']) return 'Email (SMTP) is not set up in Settings.';
            $opts = $m['opts'];
            $opts['from_name'] = trim(getPlatformSetting('from_name', getPlatformSetting('platform_name', 'BMS'))) . ' Support';
            if (isset($opts['smtp'])) $opts['smtp']['from_name'] = $opts['from_name'];
            return sendEmail($to, $subject, $html, $opts) ? null : (mailer_last_error() ?: 'The mail server did not accept the message.');
        } catch (Throwable $e) {
            error_log('supportMailDeliver: ' . $e->getMessage());
            return $e->getMessage();
        }
    }
}

if (!function_exists('supportMailSendLogged')) {
    /** Record, send, record the outcome. A process that dies half-way leaves a 'pending' row the retry picks up. */
    function supportMailSendLogged(int $ticketId, string $kind, string $to, string $subject, string $html): bool
    {
        $logId = 0;
        try {
            getControlPdo()->prepare("INSERT INTO support_mail_log (ticket_id, kind, to_email, subject, html, status, next_try_at)
                                      VALUES (?, ?, ?, ?, ?, 'pending', NOW() + INTERVAL 10 MINUTE)")
                ->execute([$ticketId, $kind, $to, $subject, $html]);
            $logId = (int)getControlPdo()->lastInsertId();
        } catch (Throwable $e) {
            error_log('supportMailSendLogged: ' . $e->getMessage());
        }
        $error = supportMailDeliver($to, $subject, $html);
        if ($logId) supportMailRecord($logId, $error);
        return $error === null;
    }
}

if (!function_exists('supportMailRecord')) {
    /** Outcome of one try. Waits 10, 20, 40 … minutes between tries (6 hours at most). The body is dropped once sent. */
    function supportMailRecord(int $logId, ?string $error): void
    {
        try {
            if ($error === null) {
                getControlPdo()->prepare("UPDATE support_mail_log SET status = 'sent', attempts = attempts + 1, error = NULL, html = NULL, next_try_at = NULL, sent_at = NOW() WHERE id = ?")->execute([$logId]);
            } else {
                getControlPdo()->prepare("UPDATE support_mail_log SET status = 'failed', error = ?, next_try_at = NOW() + INTERVAL LEAST(360, 10 * POW(2, LEAST(attempts, 6))) MINUTE, attempts = attempts + 1 WHERE id = ?")
                    ->execute([mb_substr($error, 0, 500), $logId]);
            }
        } catch (Throwable $e) {
            error_log('supportMailRecord: ' . $e->getMessage());
        }
    }
}

if (!function_exists('supportMailRetry')) {
    /**
     * Try unsent emails again. With a ticket: that request's, now (the agent pressed the button).
     * Without: everything due from the last few days — not old overdue reminders, a newer one replaces them.
     * Stops after 2 failures in a row: the mail server is down, and each try can take 20 seconds.
     * @return array{sent:int, failed:int}
     */
    function supportMailRetry(?int $ticketId = null): array
    {
        $out = ['sent' => 0, 'failed' => 0];
        if (!defined('SUPPORT_MAIL_CAPTURE_FILE') && !supportMailConfigured()) return $out;
        try {
            $pdo = getControlPdo();
            $where = $ticketId !== null ? 'ticket_id = ' . $ticketId
                : "next_try_at <= NOW() AND kind <> 'overdue' AND created_at > NOW() - INTERVAL " . SUPPORT_MAIL_RETRY_DAYS . ' DAY';
            $rows = $pdo->query("SELECT * FROM support_mail_log WHERE status <> 'sent' AND html IS NOT NULL AND {$where} ORDER BY id DESC LIMIT 20")->fetchAll(PDO::FETCH_ASSOC);
            // Claim by the exact time read, so two runs never send the same email.
            $claim = $pdo->prepare("UPDATE support_mail_log SET next_try_at = NOW() + INTERVAL 11 MINUTE WHERE id = ? AND status <> 'sent' AND attempts = ? AND next_try_at <=> ?");
            $inRow = 0;
            foreach ($rows as $r) {
                $claim->execute([(int)$r['id'], (int)$r['attempts'], $r['next_try_at']]);
                if ($claim->rowCount() === 0) continue;
                $error = supportMailDeliver((string)$r['to_email'], (string)$r['subject'], (string)$r['html']);
                supportMailRecord((int)$r['id'], $error);
                if ($error === null) { $out['sent']++; $inRow = 0; continue; }
                $out['failed']++;
                if (++$inRow >= 2) break;
            }
        } catch (Throwable $e) {
            error_log('supportMailRetry: ' . $e->getMessage());
        }
        return $out;
    }
}

if (!function_exists('supportMailForTicket')) {
    /** Latest emails of one request, newest first. */
    function supportMailForTicket(int $ticketId, int $limit = 10): array
    {
        try {
            $st = getControlPdo()->prepare('SELECT id, kind, to_email, status, attempts, error, created_at, sent_at FROM support_mail_log WHERE ticket_id = ? ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)));
            $st->execute([$ticketId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('supportMailStates')) {
    /**
     * For the inbox: [ticket_id => ['status' => 'sent'|'failed', 'error' => ?string]]. Only the latest
     * email of each kind to each address counts, so an old failure followed by a success is not shown.
     */
    function supportMailStates(array $ticketIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ticketIds))));
        if (!$ids) return [];
        try {
            $in = implode(',', $ids);
            $rows = getControlPdo()->query("SELECT l.ticket_id, l.status, l.error FROM support_mail_log l
                JOIN (SELECT MAX(id) id FROM support_mail_log WHERE ticket_id IN ({$in}) GROUP BY ticket_id, kind, to_email) x ON x.id = l.id
                WHERE l.status <> 'pending'")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $r) {
            $id = (int)$r['ticket_id'];
            if ($r['status'] === 'failed') $out[$id] = ['status' => 'failed', 'error' => $r['error']];
            elseif (!isset($out[$id])) $out[$id] = ['status' => 'sent', 'error' => null];
        }
        return $out;
    }
}
