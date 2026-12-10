<?php
/**
 * core/sms_outbox.php — the company's SMS queue and log (`sms_outbox`, core/sms_schema.php).
 *
 * Every SMS a company sends is one row here, written BEFORE the provider is called, so a crash
 * mid-send still leaves a trace. The control database's sms_messages row (same id) holds the
 * accounting (core/sms_wallet.php). Ported from LMS core/outbox.php (sms_plan.md phase 0).
 *
 * Rules carried over from LMS:
 *  - Secrets (login codes, temporary passwords) are stored masked and never retried: a masked
 *    body cannot be sent again (sms_plan.md A15).
 *  - Times come from MySQL (NOW()), never PHP, so retry back-off cannot drift between clocks.
 *  - Only rows the WORKER claimed go back to the queue when stale. A row left 'sending' by an
 *    immediate send is failed instead (its body may be masked; resending would deliver a stale
 *    message). Resending a claimed row is safe: the wallet refuses a message whose earlier
 *    attempt has no known outcome and answers "already sent" for one that went.
 *  - Messages that waited too long are cancelled with a reason, never sent late (a reminder for a
 *    debt already paid would be wrong and would cost the company SMS).
 *
 * Every function takes the company's PDO explicitly and never throws.
 */

if (!function_exists('smsOutboxSecretList')) {
    /** The non-empty secrets named by a send's 'secret' option (a string or a list), longest first. */
    function smsOutboxSecretList($secret): array
    {
        $list = is_array($secret) ? $secret : [$secret];
        $list = array_values(array_filter(array_map('strval', $list), fn($s) => trim($s) !== ''));
        usort($list, fn($a, $b) => strlen($b) <=> strlen($a));
        return $list;
    }
}

if (!function_exists('smsOutboxMaskSecrets')) {
    /** $text with every secret (and its HTML-escaped form) replaced by ******. */
    function smsOutboxMaskSecrets(string $text, $secret): string
    {
        foreach (smsOutboxSecretList($secret) as $s) {
            $text = str_replace([$s, htmlspecialchars($s, ENT_QUOTES, 'UTF-8')], '******', $text);
        }
        return $text;
    }
}

if (!function_exists('smsOutboxInsert')) {
    /**
     * Record a message and return its id. 0 when it could not be recorded OR when its dedupe_key
     * was already used (the same message was queued before) — see $GLOBALS['__sms_outbox_duplicate'].
     *
     * @param array $opts status ('queued'|'sending'), segments, max_attempts, delay_seconds,
     *                    context_type, context_id, customer_id, warehouse_id, created_by,
     *                    dedupe_key, secret (string|string[])
     */
    function smsOutboxInsert(PDO $pdo, string $recipient, string $body, array $opts = []): int
    {
        $GLOBALS['__sms_outbox_duplicate'] = false;
        $max = max(1, (int)($opts['max_attempts'] ?? 3));
        if (smsOutboxSecretList($opts['secret'] ?? null)) {
            $body = smsOutboxMaskSecrets($body, $opts['secret']);
            $max = 1;
        }
        $status = ($opts['status'] ?? 'queued') === 'sending' ? 'sending' : 'queued';
        $delay  = max(0, (int)($opts['delay_seconds'] ?? 0));
        try {
            $st = $pdo->prepare("
                INSERT IGNORE INTO sms_outbox
                    (recipient, body, status, attempts, max_attempts, next_attempt_at, segments,
                     context_type, context_id, customer_id, warehouse_id, dedupe_key, created_by)
                VALUES (?, ?, ?, 0, ?, " . ($status === 'queued' ? 'NOW() + INTERVAL ? SECOND' : 'NULL + ?') . ",
                        ?, ?, ?, ?, ?, ?, ?)
            ");
            $st->execute([
                mb_substr($recipient, 0, 20),
                $body,
                $status,
                $max,
                $delay,
                max(1, min(65535, (int)($opts['segments'] ?? 1))),
                mb_substr((string)($opts['context_type'] ?? 'manual'), 0, 40),
                isset($opts['context_id']) && $opts['context_id'] !== null ? (int)$opts['context_id'] : null,
                isset($opts['customer_id']) && $opts['customer_id'] ? (int)$opts['customer_id'] : null,
                isset($opts['warehouse_id']) && $opts['warehouse_id'] ? (int)$opts['warehouse_id'] : null,
                isset($opts['dedupe_key']) && $opts['dedupe_key'] !== '' ? mb_substr((string)$opts['dedupe_key'], 0, 191) : null,
                isset($opts['created_by']) && $opts['created_by'] ? (int)$opts['created_by'] : null,
            ]);
            if ($st->rowCount() === 0) {
                $GLOBALS['__sms_outbox_duplicate'] = true;
                return 0;
            }
            return (int)$pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('smsOutboxInsert: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('smsOutboxMark')) {
    /**
     * Record an attempt's outcome. 'failed' goes back to 'queued' with back-off (attempt² minutes:
     * 1, 4, 9 …) until max_attempts is spent, unless $fields['final'] says it would only fail again
     * (a refused number, no SMS left, switched off) — then it stays 'failed' for a person to see.
     *
     * @param array $fields provider_message_id, segments, cost, error, final (bool)
     */
    function smsOutboxMark(PDO $pdo, int $id, string $status, array $fields = []): void
    {
        if ($id <= 0) return;
        try {
            $st = $pdo->prepare('SELECT attempts, max_attempts FROM sms_outbox WHERE id = ?');
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) return;
            $attempts = (int)$row['attempts'] + 1;
            $max      = (int)$row['max_attempts'];
            $backoff  = null;
            if ($status === 'failed' && $attempts < $max && empty($fields['final'])) {
                $status  = 'queued';
                $backoff = 60 * $attempts * $attempts;
            }
            $sets = ['status = ?', 'attempts = ?', 'last_error = ?'];
            $args = [$status, $attempts, isset($fields['error']) && $fields['error'] !== null ? mb_substr((string)$fields['error'], 0, 255) : null];
            if ($status === 'sent') { $sets[] = 'sent_at = NOW()'; $sets[] = 'next_attempt_at = NULL'; }
            elseif ($backoff !== null) { $sets[] = 'next_attempt_at = NOW() + INTERVAL ? SECOND'; $args[] = $backoff; }
            else { $sets[] = 'next_attempt_at = NULL'; }
            foreach (['provider_message_id' => 64, 'delivery_status' => 20] as $col => $len) {
                if (array_key_exists($col, $fields)) { $sets[] = "$col = ?"; $args[] = $fields[$col] === null ? null : mb_substr((string)$fields[$col], 0, $len); }
            }
            if (array_key_exists('segments', $fields) && $fields['segments'] !== null) { $sets[] = 'segments = ?'; $args[] = max(1, (int)$fields['segments']); }
            if (array_key_exists('cost', $fields)) { $sets[] = 'cost = ?'; $args[] = $fields['cost'] === null ? null : round((float)$fields['cost'], 2); }
            $args[] = $id;
            $pdo->prepare('UPDATE sms_outbox SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($args);
        } catch (Throwable $e) {
            error_log('smsOutboxMark: ' . $e->getMessage());
        }
    }
}

if (!function_exists('smsOutboxClaimDue')) {
    /**
     * Atomically claim up to $limit due queued messages for this worker and return them.
     * The claim token sits in last_error ('claim:<token>') so two workers never take the same row.
     */
    function smsOutboxClaimDue(PDO $pdo, int $limit = 50): array
    {
        try {
            $token = 'claim:' . bin2hex(random_bytes(8));
            // Bulk SMS go only 08:00-20:00 East Africa Time: outside those hours a due batch waits for the morning.
            $eatHour = (int)(new DateTimeImmutable('now', new DateTimeZone('Africa/Dar_es_Salaam')))->format('G');
            $bulkOk = $eatHour >= 8 && $eatHour < 20;
            $pdo->prepare("UPDATE sms_outbox SET status = 'sending', last_error = ?
                            WHERE status = 'queued' AND (next_attempt_at IS NULL OR next_attempt_at <= NOW())"
                          . ($bulkOk ? '' : " AND context_type <> 'bulk_sms'") . "
                            ORDER BY id LIMIT " . max(1, min(500, $limit)))
                ->execute([$token]);
            $st = $pdo->prepare("SELECT * FROM sms_outbox WHERE status = 'sending' AND last_error = ? ORDER BY id");
            $st->execute([$token]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('smsOutboxClaimDue: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('smsOutboxReleaseStale')) {
    /**
     * Rows stuck in 'sending' longer than $minutes: worker-claimed ones return to the queue (the
     * wallet stops a double charge), immediate-send ones are failed with a reason. Rows marked
     * 'waiting:' (NextSMS gave no clear answer; the wallet holds the SMS) are left alone: the
     * outcome lookup settles them (smsOutboxSyncFromWallet). Returns rows changed.
     */
    function smsOutboxReleaseStale(PDO $pdo, int $minutes = 15): int
    {
        $m = max(1, $minutes);
        try {
            $a = $pdo->prepare("UPDATE sms_outbox SET status = 'queued', next_attempt_at = NOW()
                                 WHERE status = 'sending' AND last_error LIKE 'claim:%' AND max_attempts > 1
                                   AND updated_at < (NOW() - INTERVAL ? MINUTE)");
            $a->execute([$m]);
            $b = $pdo->prepare("UPDATE sms_outbox SET status = 'failed', next_attempt_at = NULL,
                                       last_error = 'Interrupted while sending; not retried automatically.'
                                 WHERE status = 'sending' AND updated_at < (NOW() - INTERVAL ? MINUTE)
                                   AND (last_error IS NULL OR last_error NOT LIKE 'waiting:%')");
            $b->execute([$m]);
            return $a->rowCount() + $b->rowCount();
        } catch (Throwable $e) {
            error_log('smsOutboxReleaseStale: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('smsOutboxCancelStale')) {
    /** Cancel queued messages that fell due more than $hours ago (never sent late). Returns rows cancelled. */
    function smsOutboxCancelStale(PDO $pdo, int $hours = 48): int
    {
        $h = max(1, $hours);
        try {
            $st = $pdo->prepare("UPDATE sms_outbox
                                    SET status = 'cancelled', next_attempt_at = NULL,
                                        last_error = CONCAT('Not sent: waited more than ', ?, ' hours in the queue.')
                                  WHERE status = 'queued' AND COALESCE(next_attempt_at, created_at) < (NOW() - INTERVAL ? HOUR)");
            $st->execute([$h, $h]);
            return $st->rowCount();
        } catch (Throwable $e) {
            error_log('smsOutboxCancelStale: ' . $e->getMessage());
            return 0;
        }
    }
}
