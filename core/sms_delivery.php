<?php
/**
 * core/sms_delivery.php — delivery, settling and reconciliation for the platform SMS account (sms_plan.md phase 8).
 *
 *  - DELIVERY: NextSMS is asked about BMS's own sent messages by messageId, for 48 hours (GET /api/v2/reports?
 *    messageId=, repeatable). Delivered → 'delivered'; expired / rejected / undeliverable → 'undelivered' with the
 *    reason in plain words. The charge stands either way (NextSMS charges on sending).
 *  - SETTLING: a send with no clear answer ('unknown'), or left 'holding' by a stopped process, is looked up by its
 *    reference (GET /api/v2/logs?reference=): found and accepted → charged with NextSMS's own count; found and refused,
 *    or not found after BMS_SMS_SETTLE_GIVE_UP_MIN minutes → the hold is released. Never resent from here.
 *  - COMPANY SYNC: each company's worker run copies the outcome back to its own sms_outbox (a waiting row becomes
 *    sent or failed; delivery_status filled), so the company's Messages tab shows it (smsOutboxSyncFromWallet).
 *  - RECONCILIATION (once a day): the fall of NextSMS's balance since the last check (plus NextSMS top-ups recorded
 *    in between) against what BMS recorded sending LIVE. The account is shared (other systems, resale), so a fall
 *    larger than BMS's record is normal: it is shown as "used outside BMS", never alerted. Only a fall SMALLER than
 *    BMS recorded (by more than the tolerance) alerts: BMS charged companies for SMS NextSMS did not charge, or a
 *    top-up was not recorded here.
 *  - STOCK (once a day): NextSMS balance unreadable, NextSMS holding less than BMS's remaining allocation (not
 *    covered), or SMS free in the BMS allocation below the alert level → one alert.
 *
 * Run by cron/sms_status.php (every 5 minutes; reconciliation and stock once a day). Never throws.
 */
require_once __DIR__ . '/sms_wallet.php';

if (!defined('BMS_SMS_DELIVERY_HOURS'))     define('BMS_SMS_DELIVERY_HOURS', 48);
if (!defined('BMS_SMS_DELIVERY_EVERY_MIN')) define('BMS_SMS_DELIVERY_EVERY_MIN', 5);
if (!defined('BMS_SMS_SETTLE_AFTER_MIN'))   define('BMS_SMS_SETTLE_AFTER_MIN', 2);    // an 'unknown' is looked up after this
if (!defined('BMS_SMS_HOLDING_STALE_MIN'))  define('BMS_SMS_HOLDING_STALE_MIN', 15);  // a 'holding' this old was abandoned
if (!defined('BMS_SMS_SETTLE_GIVE_UP_MIN')) define('BMS_SMS_SETTLE_GIVE_UP_MIN', 60); // not in NextSMS's logs by then = never sent

if (!function_exists('nextsmsResultRows')) {
    /** The rows of a reports / logs answer ('results', 'messages' or 'data'). */
    function nextsmsResultRows(?array $json): array
    {
        $rows = $json['results'] ?? $json['messages'] ?? $json['data'] ?? [];
        return array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
    }
}

if (!function_exists('nextsmsOutcome')) {
    /** ['delivered'|'undelivered'|'pending'|'refused', reason] from one report / log row's status. */
    function nextsmsOutcome(array $row): array
    {
        $group = strtoupper((string)($row['status']['groupName'] ?? ''));
        $name  = (string)($row['status']['name'] ?? '');
        $desc  = (string)($row['status']['description'] ?? '');
        if ($group === 'DELIVERED') return ['delivered', null];
        if ($group === 'PENDING' || $group === '') return ['pending', null];
        if ($group === 'REJECTED' || strpos($group, 'FAILED') === 0 || strpos(strtoupper($name), 'REJECTED') === 0) {
            return ['refused', nextsmsPlainReason($group, $name, $desc)];
        }
        // UNDELIVERABLE, EXPIRED and the like: NextSMS took it (and charged) but it did not reach the phone.
        return ['undelivered', nextsmsPlainReason($group, $name, $desc)];
    }
}

if (!function_exists('smsDeliveryCheck')) {
    /** @return array{checked:int, delivered:int, undelivered:int, pending:int, error:?string} */
    function smsDeliveryCheck(int $limit = 200): array
    {
        $out = ['checked' => 0, 'delivered' => 0, 'undelivered' => 0, 'pending' => 0, 'error' => null];
        if ($why = smsPlatformRefusal()) { $out['error'] = $why; return $out; }
        try {
            $ctl = getControlPdo();
            $rows = $ctl->query("SELECT id, provider_message_id FROM sms_messages
                                  WHERE status = 'sent' AND provider_message_id IS NOT NULL
                                    AND sent_at >= NOW() - INTERVAL " . (int)BMS_SMS_DELIVERY_HOURS . " HOUR
                                    AND (delivery_checked_at IS NULL OR delivery_checked_at <= NOW() - INTERVAL " . (int)BMS_SMS_DELIVERY_EVERY_MIN . " MINUTE)
                                  ORDER BY id LIMIT " . max(1, min(1000, $limit)))->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
            return $out;
        }
        $token = (string)smsPlatformAccount()['token'];
        foreach ($rows as $m) {
            [$code, $json, $err] = nextsmsRequest($token, 'GET', '/api/v2/reports?messageId=' . rawurlencode((string)$m['provider_message_id']), null, 20);
            smsPlatformAfterCall($code);
            if ($code === 401) { $out['error'] = 'NextSMS refused the token; delivery checks stopped.'; break; }
            if ($err !== null) { $out['error'] = $err; continue; }   // asked again next round
            $out['checked']++;
            $row = null;
            foreach (nextsmsResultRows($json) as $r) if ((string)($r['messageId'] ?? '') === (string)$m['provider_message_id']) { $row = $r; break; }
            [$state, $reason] = $row !== null ? nextsmsOutcome($row) : ['pending', null];
            if ($state === 'delivered') {
                $ctl->prepare("UPDATE sms_messages SET status = 'delivered', delivered_at = NOW(), done_at = NOW(), delivery_checked_at = NOW() WHERE id = ? AND status = 'sent'")
                    ->execute([(int)$m['id']]);
                $out['delivered']++;
            } elseif ($state === 'undelivered' || $state === 'refused') {
                $ctl->prepare("UPDATE sms_messages SET status = 'undelivered', reason = ?, done_at = NOW(), delivery_checked_at = NOW() WHERE id = ? AND status = 'sent'")
                    ->execute([mb_substr('Not delivered: ' . (string)$reason, 0, 255), (int)$m['id']]);
                $out['undelivered']++;
            } else {
                $ctl->prepare('UPDATE sms_messages SET delivery_checked_at = NOW() WHERE id = ?')->execute([(int)$m['id']]);
                $out['pending']++;
            }
        }
        return $out;
    }
}

if (!function_exists('smsSettleOutstanding')) {
    /** @return array{checked:int, charged:int, released:int, waiting:int, error:?string} */
    function smsSettleOutstanding(int $limit = 100): array
    {
        $out = ['checked' => 0, 'charged' => 0, 'released' => 0, 'waiting' => 0, 'error' => null];
        if ($why = smsPlatformRefusal()) { $out['error'] = $why; return $out; }
        try {
            $ctl = getControlPdo();
            $rows = $ctl->query("SELECT id, TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS age FROM sms_messages
                                  WHERE (status = 'unknown' AND created_at <= NOW() - INTERVAL " . (int)BMS_SMS_SETTLE_AFTER_MIN . " MINUTE)
                                     OR (status = 'holding' AND created_at <= NOW() - INTERVAL " . (int)BMS_SMS_HOLDING_STALE_MIN . " MINUTE)
                                  ORDER BY id LIMIT " . max(1, min(1000, $limit)))->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
            return $out;
        }
        $token = (string)smsPlatformAccount()['token'];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $st = $ctl->prepare('SELECT * FROM sms_messages WHERE id = ?');
            $st->execute([$id]);
            $m = $st->fetch(PDO::FETCH_ASSOC);
            if (!$m || !in_array($m['status'], ['unknown', 'holding'], true)) continue;
            [$code, $json, $err] = nextsmsRequest($token, 'GET', '/api/v2/logs?reference=' . rawurlencode((string)$m['reference']), null, 20);
            smsPlatformAfterCall($code);
            if ($code === 401) { $out['error'] = 'NextSMS refused the token; settling stopped.'; break; }
            if ($err !== null) { $out['error'] = $err; continue; }
            $out['checked']++;
            $found = null;
            foreach (nextsmsResultRows($json) as $r) if ((string)($r['reference'] ?? '') === (string)$m['reference']) { $found = $r; break; }
            if ($found === null && (int)$row['age'] < BMS_SMS_SETTLE_GIVE_UP_MIN) { $out['waiting']++; continue; }   // logs may lag
            [$state, $reason] = $found !== null ? nextsmsOutcome($found) : ['refused', 'NextSMS has no record of it, so it was not sent'];

            $ctl->beginTransaction();
            try {
                $lock = $ctl->prepare('SELECT * FROM sms_messages WHERE id = ? FOR UPDATE');
                $lock->execute([$id]);
                $m = $lock->fetch(PDO::FETCH_ASSOC);
                if (!$m || !in_array($m['status'], ['unknown', 'holding'], true)) { $ctl->commit(); continue; }
                $payer = (int)$m['paid_by'];
                $held  = (int)$m['parts_held'];
                if ($state === 'refused') {
                    smsWalletLedgerAdd($payer, 'release', $held, 0.0, $id, (string)$m['reference']);
                    $ctl->prepare("UPDATE sms_messages SET status = 'failed', reason = ?, done_at = NOW() WHERE id = ?")
                        ->execute([mb_substr('Settled: ' . (string)$reason, 0, 255), $id]);
                    $out['released']++;
                } else {
                    // NextSMS took it: charge its own count at the price recorded with the hold.
                    $parts = isset($found['smsCount']) && is_numeric($found['smsCount']) ? max(1, (int)$found['smsCount']) : max(1, $held);
                    $price = (float)$m['price'];
                    $unit  = is_array($found['price'] ?? null) ? (float)($found['price']['pricePerMessage'] ?? 0)
                           : (is_numeric($found['price'] ?? null) ? (float)$found['price'] / $parts : 0.0);
                    $cost  = $unit > 0 ? $unit * $parts : $parts * (float)smsWalletSetting('sms_cost_per_part');
                    smsWalletLedgerAdd($payer, 'release', $held, 0.0, $id, (string)$m['reference']);
                    smsWalletLedgerAdd($payer, 'charge', -$parts, $parts * $price, $id, (string)$m['reference']);
                    $status = $state === 'delivered' ? 'delivered' : ($state === 'undelivered' ? 'undelivered' : 'sent');
                    $ctl->prepare("UPDATE sms_messages SET status = ?, parts = ?, cost = ?, provider_message_id = ?, sent_at = COALESCE(sent_at, NOW()),
                                          reason = ?, done_at = IF(? = 'sent', NULL, NOW()), delivered_at = IF(? = 'delivered', NOW(), NULL) WHERE id = ?")
                        ->execute([$status, $parts, $cost, isset($found['messageId']) ? (string)$found['messageId'] : null,
                                   $state === 'undelivered' ? mb_substr('Not delivered: ' . (string)$reason, 0, 255) : null, $status, $status, $id]);
                    $out['charged']++;
                }
                $ctl->commit();
            } catch (Throwable $e) {
                if ($ctl->inTransaction()) $ctl->rollBack();
                $out['error'] = $e->getMessage();
            }
        }
        return $out;
    }
}

if (!function_exists('smsOutboxSyncFromWallet')) {
    /**
     * In one company's database: copy settled outcomes and delivery reports from the control registry into its
     * sms_outbox. A row waiting for an unclear send becomes 'sent' or 'failed'; a sent row of the last 48 hours gets
     * delivery_status 'delivered' or 'undelivered' (with the reason). Never throws.
     * @return array{settled:int, delivery:int}
     */
    function smsOutboxSyncFromWallet(PDO $pdo, int $tenantId): array
    {
        $out = ['settled' => 0, 'delivery' => 0];
        if ($tenantId <= 0) return $out;
        try {
            require_once __DIR__ . '/sms_schema.php';
            if (!smsSchemaTableExists($pdo, 'sms_outbox')) return $out;
            $ctl = getControlPdo();
            $waiting = $pdo->query("SELECT id FROM sms_outbox WHERE status = 'sending' AND last_error LIKE 'waiting:%' ORDER BY id LIMIT 500")->fetchAll(PDO::FETCH_COLUMN);
            $recent = $pdo->query("SELECT id FROM sms_outbox WHERE status = 'sent' AND sent_at >= NOW() - INTERVAL " . ((int)BMS_SMS_DELIVERY_HOURS + 24) . " HOUR
                                     AND (delivery_status IS NULL OR delivery_status NOT IN ('delivered','undelivered')) ORDER BY id LIMIT 1000")->fetchAll(PDO::FETCH_COLUMN);
            $ids = array_values(array_unique(array_map('intval', array_merge($waiting, $recent))));
            if (!$ids) return $out;
            $st = $ctl->prepare('SELECT outbox_id, status, parts, price, provider_message_id, reason FROM sms_messages
                                  WHERE tenant_id = ? AND outbox_id IN (' . implode(',', $ids) . ')');
            $st->execute([$tenantId]);
            $waitingSet = array_flip(array_map('intval', $waiting));
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $oid = (int)$m['outbox_id'];
                $s = (string)$m['status'];
                if (isset($waitingSet[$oid])) {
                    if (in_array($s, ['sent', 'delivered', 'undelivered'], true)) {
                        $pdo->prepare("UPDATE sms_outbox SET status = 'sent', sent_at = COALESCE(sent_at, NOW()), next_attempt_at = NULL, last_error = NULL,
                                              segments = COALESCE(?, segments), cost = ?, provider_message_id = COALESCE(?, provider_message_id)
                                        WHERE id = ? AND status = 'sending'")
                            ->execute([$m['parts'] !== null ? (int)$m['parts'] : null,
                                       $m['parts'] !== null ? round((int)$m['parts'] * (float)$m['price'], 2) : null, $m['provider_message_id'], $oid]);
                        $out['settled']++;
                    } elseif (in_array($s, ['failed', 'refused', 'rejected'], true)) {
                        $pdo->prepare("UPDATE sms_outbox SET status = 'failed', next_attempt_at = NULL, last_error = ? WHERE id = ? AND status = 'sending'")
                            ->execute([mb_substr((string)($m['reason'] ?: 'Not sent.'), 0, 255), $oid]);
                        $out['settled']++;
                        continue;
                    } else {
                        continue;   // still unknown
                    }
                }
                if ($s === 'delivered' || $s === 'undelivered') {
                    $pdo->prepare("UPDATE sms_outbox SET delivery_status = ?, last_error = IF(? = 'undelivered', ?, last_error) WHERE id = ? AND status = 'sent'")
                        ->execute([$s, $s, mb_substr((string)$m['reason'], 0, 255), $oid]);
                    $out['delivery']++;
                }
            }
        } catch (Throwable $e) {
            error_log('smsOutboxSyncFromWallet: ' . $e->getMessage());
        }
        return $out;
    }
}

if (!function_exists('smsReconcile')) {
    /**
     * Compare NextSMS's balance with what BMS recorded, since the last check (the first run only takes a snapshot).
     * Once a day unless $force. Stores the day's row in sms_reconciliations. gap = fall − BMS recorded: positive is
     * SMS used outside BMS on the shared account (normal, not alerted); an alert only when gap < −tolerance.
     */
    function smsReconcile(bool $force = false): array
    {
        try {
            $ctl = getControlPdo();
            $today = (string)$ctl->query('SELECT CURDATE()')->fetchColumn();
            if (!$force && smsPlatformSettingGet('sms_reconcile_day') === $today) return ['done' => false, 'row' => null, 'message' => 'Already reconciled today.'];
            $bal = smsPlatformBalance();
            if ($bal['amount'] === null) return ['done' => false, 'row' => null, 'message' => 'NextSMS balance unreadable: ' . (string)$bal['error']];
            smsPlatformSettingPut('sms_provider_balance', (string)$bal['amount']);
            $now = (string)$ctl->query('SELECT NOW()')->fetchColumn();
            $snap = json_decode((string)smsPlatformSettingGet('sms_reconcile_snapshot'), true);
            smsPlatformSettingPut('sms_reconcile_snapshot', json_encode(['at' => $now, 'balance' => (float)$bal['amount']]));
            smsPlatformSettingPut('sms_reconcile_day', $today);
            if (!is_array($snap) || !isset($snap['at'], $snap['balance'])) {
                return ['done' => true, 'row' => null, 'message' => 'First check: NextSMS balance noted (TZS ' . number_format((float)$bal['amount'], 2) . ').'];
            }
            $from = (string)$snap['at'];
            $q = $ctl->prepare("SELECT COALESCE(SUM(amount), 0) FROM sms_ledger WHERE type = 'provider_topup' AND created_at > ? AND created_at <= ?");
            $q->execute([$from, $now]);
            $topups = (float)$q->fetchColumn();
            $q = $ctl->prepare("SELECT COALESCE(SUM(cost), 0) FROM sms_messages WHERE mode = 'live' AND status IN ('sent','delivered','undelivered')
                                   AND sent_at > ? AND sent_at <= ?");
            $q->execute([$from, $now]);
            $recorded = round((float)$q->fetchColumn(), 2);
            $fall = round((float)$snap['balance'] + $topups - (float)$bal['amount'], 2);
            $gap = round($fall - $recorded, 2);
            $tol = (float)smsWalletSetting('sms_reconcile_tolerance');
            $alert = $gap < -$tol;
            $ctl->prepare('INSERT INTO sms_reconciliations (day, period_from, period_to, opening_balance, topups, closing_balance, provider_fall, recorded_cost, gap, alerted)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                           ON DUPLICATE KEY UPDATE period_from = VALUES(period_from), period_to = VALUES(period_to), opening_balance = VALUES(opening_balance),
                                                   topups = VALUES(topups), closing_balance = VALUES(closing_balance), provider_fall = VALUES(provider_fall),
                                                   recorded_cost = VALUES(recorded_cost), gap = VALUES(gap), alerted = VALUES(alerted)')
                ->execute([$today, $from, $now, (float)$snap['balance'], $topups, (float)$bal['amount'], $fall, $recorded, $gap, $alert ? 1 : 0]);
            if ($alert) {
                smsPlatformAlert('SMS reconciliation: NextSMS charged TZS ' . number_format(-$gap, 2) . ' less than BMS recorded',
                    'Since ' . $from . ' NextSMS\'s balance fell by TZS ' . number_format($fall, 2) . ' (top-ups recorded: TZS ' . number_format($topups, 2)
                    . '), while BMS recorded TZS ' . number_format($recorded, 2) . ' of live SMS. '
                    . 'Likely a NextSMS top-up that was not recorded here, or a NextSMS refund. Check the NextSMS statement.');
            }
            $st = $ctl->prepare('SELECT * FROM sms_reconciliations WHERE day = ?');
            $st->execute([$today]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            return ['done' => true, 'row' => $row, 'message' => sprintf('Fall TZS %.2f, recorded TZS %.2f, gap TZS %.2f%s.', $fall, $recorded, $gap, $alert ? ' (alerted)' : '')];
        } catch (Throwable $e) {
            error_log('smsReconcile: ' . $e->getMessage());
            return ['done' => false, 'row' => null, 'message' => $e->getMessage()];
        }
    }
}

if (!function_exists('smsStockCheck')) {
    /**
     * Once a day (unless $force): one alert when NextSMS's balance cannot be read, when NextSMS holds fewer SMS than
     * BMS still has from its allocation (not covered: other systems used them), or when the SMS free in the BMS
     * allocation are below sms_free_stock_alert (default 1000; only once something has been allocated).
     * Returns ['state' => ok|low|uncovered|unreadable|skipped, 'free' => ?int].
     */
    function smsStockCheck(bool $force = false): array
    {
        try {
            $today = (string)getControlPdo()->query('SELECT CURDATE()')->fetchColumn();
            if (!$force && smsPlatformSettingGet('sms_stock_check_day') === $today) return ['state' => 'skipped', 'free' => null];
            smsPlatformSettingPut('sms_stock_check_day', $today);
            $stock = smsWalletFreeStock(smsProviderBalanceCached(0, true));
            if ($stock['provider_parts'] === null) {
                smsPlatformAlert('NextSMS balance cannot be read', 'The daily stock check could not read the NextSMS balance, so no SMS can be given until it can. Check the server file and NextSMS.');
                return ['state' => 'unreadable', 'free' => null];
            }
            $min = (int)(smsPlatformSettingGet('sms_free_stock_alert') ?? '');
            $min = $min > 0 ? $min : 1000;
            $detail = 'NextSMS holds ' . number_format((int)$stock['provider_parts']) . ' SMS; BMS still has ' . number_format(max(0, $stock['bms_remaining']))
                    . ' of its allocation (companies ' . number_format($stock['companies']) . ', reserve ' . number_format($stock['reserve'])
                    . ', free ' . number_format($stock['free']) . ').';
            if ($stock['short'] > 0) {
                smsPlatformAlert('SMS allocation not covered: top up NextSMS', 'NextSMS holds ' . number_format($stock['short'])
                    . ' SMS fewer than BMS still has from its allocation (other systems on the account used them). '
                    . 'No more SMS can be given until NextSMS is topped up. ' . $detail);
                return ['state' => 'uncovered', 'free' => $stock['free']];
            }
            if ($stock['allocated'] > 0 && $stock['free'] < $min) {
                smsPlatformAlert('SMS stock low: ' . number_format($stock['free']) . ' free', 'Only ' . number_format($stock['free']) . ' SMS are free to give in the BMS allocation (alert below ' . number_format($min) . '). Allocate more SMS to BMS. ' . $detail);
                return ['state' => 'low', 'free' => $stock['free']];
            }
            return ['state' => 'ok', 'free' => $stock['free']];
        } catch (Throwable $e) {
            error_log('smsStockCheck: ' . $e->getMessage());
            return ['state' => 'unreadable', 'free' => null];
        }
    }
}

if (!function_exists('smsReconciliations')) {
    function smsReconciliations(int $limit = 30): array
    {
        try {
            return getControlPdo()->query('SELECT * FROM sms_reconciliations ORDER BY day DESC LIMIT ' . max(1, min(366, $limit)))->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}
