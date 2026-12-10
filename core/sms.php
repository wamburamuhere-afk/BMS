<?php
/**
 * core/sms.php — the platform SMS engine for BMS companies (sms_plan.md).
 *
 * BMS has ONE way to send an SMS: BJP's shared NextSMS account, paid from the company's prepaid
 * SMS in the control database (core/sms_wallet.php). There is no per-company gateway: the old
 * Twilio/Infobip settings never sent anything and are removed (sms_plan.md B11).
 *
 *   queueSms($pdo, $to, $body, $opts)  — preferred: recorded and sent by the worker (cron/sms_worker.php)
 *   sendSms($pdo, $to, $body, $opts)   — immediate (a login code, a test, a staff "send now")
 *   smsSendingRefusal($ctx)            — why sending is impossible right now (switches, not money)
 *   smsDrainQueue($pdo)                — the worker's tick for the current company
 *
 * $opts (both): context_type (decides kind + event — see smsKindFor()), context_id, customer_id,
 * warehouse_id, created_by, dedupe_key (queue once), secret (immediate only; stored masked).
 *
 * The result of the last failure is in sms_last_error().
 */

declare(strict_types=1);

require_once __DIR__ . '/sms_outbox.php';

if (!function_exists('sms_last_error')) {
    function sms_last_error(): string
    {
        return (string)($GLOBALS['__bms_sms_last_error'] ?? '');
    }
}

if (!function_exists('sms_set_error')) {
    /** Record why the last send failed; returns false so callers can `return sms_set_error(...)`. */
    function sms_set_error(string $msg): bool
    {
        $GLOBALS['__bms_sms_last_error'] = $msg;
        return false;
    }
}

// ─────────────────────────────────────────────────────────── numbers and sizes ──

if (!function_exists('smsNormalizeMsisdn')) {
    /**
     * Any local format → bare international number without '+':
     * 0712 345 678 / +255712345678 / 255712345678 / 712345678 → 255712345678.
     * '' when it cannot be a subscriber number (callers refuse rather than pay for a dropped SMS).
     */
    function smsNormalizeMsisdn(string $raw, string $countryCode = '255'): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') return '';
        $cc = preg_replace('/\D+/', '', $countryCode) ?: '255';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = $cc . substr($digits, 1);
        } elseif (!str_starts_with($digits, $cc) && strlen($digits) <= 10) {
            $digits = $cc . $digits;
        }
        if (strlen($digits) < 8 || strlen($digits) > 15) return '';
        // Tanzanian numbers are exactly 255 + 9 digits; a wrong length is a typo, not a number.
        if ($cc === '255' && str_starts_with($digits, '255') && strlen($digits) !== 12) return '';
        return $digits;
    }
}

if (!function_exists('smsGsm7Charset')) {
    /** GSM 03.38 basic alphabet, plus the extension table (2 septets each). */
    function smsGsm7Charset(): array
    {
        static $basic = null, $ext = null;
        if ($basic === null) {
            // "\$" matters: unescaped, "$¥èéùìòÇ" would be read as a PHP variable and those characters
            // counted as Unicode — up to 2.3x the parts charged (a bug LMS found and fixed).
            $basic = array_flip(preg_split('//u',
                "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?"
                . "¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà",
                -1, PREG_SPLIT_NO_EMPTY));
            $ext = array_flip(preg_split('//u', "^{}\\[~]|€", -1, PREG_SPLIT_NO_EMPTY));
        }
        return [$basic, $ext];
    }
}

if (!function_exists('smsSegments')) {
    /**
     * How many parts a text is charged as. One curly quote or emoji flips the whole message from
     * GSM-7 (160 / 153 per part) to Unicode (70 / 67 per part), so the screens show this before sending.
     *
     * @return array{encoding:string, length:int, segments:int, limit:int}
     */
    function smsSegments(string $text): array
    {
        [$basic, $ext] = smsGsm7Charset();
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $gsm = true; $gsmLen = 0;
        foreach ($chars as $ch) {
            if (isset($basic[$ch])) { $gsmLen += 1; }
            elseif (isset($ext[$ch])) { $gsmLen += 2; }
            else { $gsm = false; break; }
        }
        if ($gsm) { $len = $gsmLen; $single = 160; $multi = 153; }
        else      { $len = count($chars); $single = 70; $multi = 67; }
        $segments = $len === 0 ? 0 : ($len <= $single ? 1 : (int)ceil($len / $multi));
        return ['encoding' => $gsm ? 'GSM-7' : 'UCS-2', 'length' => $len, 'segments' => $segments,
                'limit' => $segments <= 1 ? $single : $multi * $segments];
    }
}

if (!function_exists('smsMaxParts')) {
    /** NextSMS refuses more than 15 parts (GSM-7) / 10 (Unicode); BMS keeps one ceiling: 10. */
    function smsMaxParts(): int
    {
        return 10;
    }
}

// ─────────────────────────────────────────────────────────────── the company ──

if (!function_exists('smsCurrentTenantId')) {
    /**
     * The company (control-database tenant id) this request or run belongs to, or null when it is
     * not a registered company (then it cannot send: there is no wallet to pay from).
     * A tenant request/run answers its own id. The main database answers the registry row that
     * points at it, if one does (BJP's own install may be registered that way).
     */
    function smsCurrentTenantId(): ?int
    {
        if (function_exists('bmsCurrentTenantId') && bmsCurrentTenantId() !== null) return (int)bmsCurrentTenantId();
        static $legacy = false;
        if ($legacy !== false) return $legacy;
        $legacy = null;
        try {
            require_once __DIR__ . '/control_db.php';
            if (!controlDbReady() || !function_exists('bmsCurrentDbName')) return null;
            $st = getControlPdo()->prepare("SELECT id FROM tenants WHERE db_name = ? AND status IN ('active','trial') ORDER BY id LIMIT 1");
            $st->execute([bmsCurrentDbName()]);
            $id = $st->fetchColumn();
            $legacy = $id === false ? null : (int)$id;
        } catch (Throwable $e) {
            $legacy = null;
        }
        return $legacy;
    }
}

// ───────────────────────────────────────────────────────────────── sending ──

if (!function_exists('smsWalletLoaded')) {
    /** The money side (phase 2). Without it nothing can be paid for, so nothing is sent. */
    function smsWalletLoaded(): bool
    {
        if (function_exists('smsWalletSendOutboxRow')) return true;
        if (!is_file(__DIR__ . '/sms_wallet.php')) return false;
        require_once __DIR__ . '/sms_wallet.php';
        return function_exists('smsWalletSendOutboxRow');
    }
}

if (!function_exists('smsSendingRefusal')) {
    /**
     * Why this company cannot send SMS of this context right now (switches and setup, not money:
     * the balance is checked per message), or null. For a page to refuse up front instead of
     * queueing messages that would all fail.
     */
    function smsSendingRefusal(string $contextType = 'manual'): ?string
    {
        if (!smsWalletLoaded()) return 'Platform SMS is not set up yet.';
        $tid = smsCurrentTenantId();
        if ($tid === null) return 'SMS is available only to companies registered on the platform.';
        [$kind, $event] = smsKindFor($contextType);
        return smsWalletRefusalBeforeHold($tid, $kind, $event);
    }
}

if (!function_exists('queueSms')) {
    /**
     * Queue an SMS for the worker. Returns the sms_outbox id, or 0 (see sms_last_error(); a repeat
     * of a dedupe_key returns 0 with $GLOBALS['__sms_outbox_duplicate'] = true and is not an error).
     * Refused up front when the company cannot send this kind of message at all.
     */
    function queueSms(PDO $pdo, string $to, string $body, array $opts = []): int
    {
        $GLOBALS['__bms_sms_last_error'] = '';
        if (smsOutboxSecretList($opts['secret'] ?? null)) {
            sms_set_error('A message carrying a secret cannot be queued; send it immediately.');
            return 0;
        }
        $msisdn = smsNormalizeMsisdn($to);
        if ($msisdn === '') { sms_set_error('Invalid phone number: ' . $to); return 0; }
        if (trim($body) === '') { sms_set_error('The message is empty.'); return 0; }
        if ($why = smsSendingRefusal((string)($opts['context_type'] ?? 'manual'))) { sms_set_error($why); return 0; }
        $id = smsOutboxInsert($pdo, $msisdn, $body, $opts + ['status' => 'queued', 'segments' => smsSegments($body)['segments']]);
        if ($id === 0 && empty($GLOBALS['__sms_outbox_duplicate'])) sms_set_error('The message could not be recorded.');
        return $id;
    }
}

if (!function_exists('sendSms')) {
    /**
     * Send one SMS now. True only when NextSMS accepted it (and it was paid for).
     * The message is recorded first (masked if it carries a secret), then sent through the wallet.
     */
    function sendSms(PDO $pdo, string $to, string $body, array $opts = []): bool
    {
        $GLOBALS['__bms_sms_last_error'] = '';
        $msisdn = smsNormalizeMsisdn($to);
        if ($msisdn === '') return sms_set_error('Invalid phone number: ' . $to);
        if (trim($body) === '') return sms_set_error('The message is empty.');
        if ($why = smsSendingRefusal((string)($opts['context_type'] ?? 'manual'))) return sms_set_error($why);
        $id = smsOutboxInsert($pdo, $msisdn, smsOutboxMaskSecrets($body, $opts['secret'] ?? null),
                              $opts + ['status' => 'sending', 'segments' => smsSegments($body)['segments']]);
        if ($id === 0) {
            return sms_set_error(!empty($GLOBALS['__sms_outbox_duplicate'])
                ? 'This message was already sent.' : 'The message could not be recorded.');
        }
        $st = $pdo->prepare('SELECT * FROM sms_outbox WHERE id = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        // The REAL text goes to NextSMS; only the masked copy is stored.
        $row['body'] = $body;
        return smsSendOutboxRow($pdo, $row);
    }
}

if (!function_exists('smsSendOutboxRow')) {
    /** Send one recorded message through the wallet and record the outcome on its row. */
    function smsSendOutboxRow(PDO $pdo, array $row): bool
    {
        $id = (int)$row['id'];
        if (!smsWalletLoaded()) {
            smsOutboxMark($pdo, $id, 'failed', ['error' => 'Platform SMS is not set up yet.', 'final' => true]);
            return sms_set_error('Platform SMS is not set up yet.');
        }
        $tid = smsCurrentTenantId();
        if ($tid === null) {
            smsOutboxMark($pdo, $id, 'failed', ['error' => 'Not a registered company: SMS cannot be paid for.', 'final' => true]);
            return sms_set_error('SMS is available only to companies registered on the platform.');
        }
        try {
            $r = smsWalletSendOutboxRow($tid, $row);
        } catch (Throwable $e) {
            $r = ['ok' => false, 'already' => false, 'error' => 'SMS error: ' . $e->getMessage(), 'final' => false, 'status' => 'failed'];
        }
        if (!empty($r['ok'])) {
            if (empty($r['already'])) {
                smsOutboxMark($pdo, $id, 'sent', ['provider_message_id' => $r['provider_message_id'] ?? null,
                                                 'cost' => $r['charge'] ?? null, 'segments' => $r['parts'] ?? null, 'error' => null]);
            } else {
                smsOutboxMark($pdo, $id, 'sent', ['error' => null]);
            }
            return true;
        }
        // No clear answer from NextSMS: the SMS stay held in the wallet until the outcome is known
        // (core/sms_delivery.php). The row waits as 'sending' with the reason; it is never resent blindly.
        if (($r['status'] ?? '') === 'unknown' || ($r['status'] ?? '') === 'holding') {
            try {
                $pdo->prepare("UPDATE sms_outbox SET status = 'sending', last_error = ? WHERE id = ?")
                    ->execute([mb_substr('waiting: ' . (string)$r['error'], 0, 255), $id]);
            } catch (Throwable $e) {
                error_log('smsSendOutboxRow: ' . $e->getMessage());
            }
            return sms_set_error((string)$r['error']);
        }
        smsOutboxMark($pdo, $id, 'failed', ['error' => $r['error'] ?? 'Not sent.', 'final' => !empty($r['final'])]);
        return sms_set_error((string)($r['error'] ?? 'Not sent.'));
    }
}

// ───────────────────────────────────────────────────────────────── the worker ──

if (!function_exists('smsStaleHours')) {
    /** The company's `sms_stale_hours` setting: a queued SMS older than this is cancelled, not sent (default 48). */
    function smsStaleHours(PDO $pdo): int
    {
        try {
            $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'sms_stale_hours' LIMIT 1");
            $st->execute();
            $v = $st->fetchColumn();
            if ($v !== false && is_numeric(trim((string)$v)) && (int)$v >= 1) return (int)$v;
        } catch (Throwable $e) {
        }
        return 48;
    }
}

if (!function_exists('smsDrainQueue')) {
    /**
     * One worker tick for the current company: return stale claims, cancel messages that waited too
     * long, then send what is due. Never throws.
     *
     * @return array{released:int, cancelled:int, claimed:int, sent:int, failed:int}
     */
    function smsDrainQueue(PDO $pdo, int $limit = 100): array
    {
        $sum = ['released' => 0, 'cancelled' => 0, 'claimed' => 0, 'sent' => 0, 'failed' => 0];
        require_once __DIR__ . '/sms_schema.php';
        if (!smsSchemaTableExists($pdo, 'sms_outbox')) return $sum;
        $sum['released']  = smsOutboxReleaseStale($pdo, 15);
        $sum['cancelled'] = smsOutboxCancelStale($pdo, smsStaleHours($pdo));
        $rows = smsOutboxClaimDue($pdo, $limit);
        $sum['claimed'] = count($rows);
        foreach ($rows as $row) {
            smsSendOutboxRow($pdo, $row) ? $sum['sent']++ : $sum['failed']++;
        }
        return $sum;
    }
}
