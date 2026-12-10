<?php
/**
 * core/sms_bulk.php — bulk SMS to customers (sms_plan.md B4, phase 9).
 *
 *  1. Who: all customers · who owes (open credit sales; overdue invoices in Smart BMS) · bought in the last N days ·
 *     a customer group · hand-picked customers.
 *  2. Narrow: one shop (customers who bought there; who owes / bought: sales of that shop), days owed (min-max).
 *     Scope always applies: the user's projects on customers, and — for a user who does not see every shop — only
 *     customers who bought in one of the user's shops.
 *  3. Preview: every recipient's text exactly as it will go (placeholders merged, the company prefix counted), who is
 *     skipped and why (no phone, invalid number, asked for no SMS), total SMS, cost, balance after; a batch that does
 *     not fit (balance, today's ceiling, too long) is refused whole, saying what is missing.
 *  4. Send now or at a time, only 08:00-20:00 East Africa Time. Rows go in sms_outbox with the text already merged
 *     (context bulk_sms, dedupe key bulk:<batch>:<customer>), so what is charged is what was previewed. The send is
 *     refused when the total differs from the preview the user saw (the list changed meanwhile).
 *  5. A campaign (marketing_campaigns) can be linked: its id is the messages' context_id.
 *
 * Placeholders: {customer_name}, {company_name}; with "who owes" also {balance} and {days}.
 */
require_once __DIR__ . '/sms.php';
require_once __DIR__ . '/sms_events.php';

if (!defined('BMS_SMS_TZ'))             define('BMS_SMS_TZ', 'Africa/Dar_es_Salaam');
if (!defined('BMS_SMS_BULK_HOUR_FROM')) define('BMS_SMS_BULK_HOUR_FROM', 8);
if (!defined('BMS_SMS_BULK_HOUR_TO'))   define('BMS_SMS_BULK_HOUR_TO', 20);
if (!defined('BMS_SMS_BULK_MAX'))       define('BMS_SMS_BULK_MAX', 5000);   // recipients in one batch

if (!function_exists('smsBulkHoursOk')) {
    /** Is $ts (default now) between 08:00 and 20:00 East Africa Time, whatever the server's zone? */
    function smsBulkHoursOk(?int $ts = null): bool
    {
        $h = (int)(new DateTimeImmutable('@' . ($ts ?? time())))->setTimezone(new DateTimeZone(BMS_SMS_TZ))->format('G');
        return $h >= BMS_SMS_BULK_HOUR_FROM && $h < BMS_SMS_BULK_HOUR_TO;
    }
}

if (!function_exists('smsBulkPlaceholders')) {
    function smsBulkPlaceholders(string $who): array
    {
        return $who === 'owes' ? ['customer_name', 'company_name', 'balance', 'days'] : ['customer_name', 'company_name'];
    }
}

if (!function_exists('smsBulkShops')) {
    /** Shops the user may choose (all for an admin or a user who sees every shop). */
    function smsBulkShops(PDO $pdo): array
    {
        try {
            return $pdo->query("SELECT w.warehouse_id, w.warehouse_name FROM warehouses w WHERE w.status = 'active'"
                               . scopeFilterSql('warehouse', 'w') . ' ORDER BY w.warehouse_name')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('smsBulkGroups')) {
    function smsBulkGroups(PDO $pdo): array
    {
        try {
            return $pdo->query("SELECT g.group_id, g.group_name, (SELECT COUNT(*) FROM customer_group_customers m WHERE m.group_id = g.group_id) AS members
                                  FROM customer_groups g WHERE g.status <> 'deleted' ORDER BY g.group_name")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('smsBulkCampaigns')) {
    function smsBulkCampaigns(PDO $pdo): array
    {
        try {
            return $pdo->query("SELECT campaign_id, campaign_name FROM marketing_campaigns WHERE COALESCE(is_deleted, 0) = 0
                                   AND COALESCE(status, '') NOT IN ('completed', 'cancelled') ORDER BY campaign_name")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('smsBulkAudience')) {
    /**
     * The matching customers, one row each: customer_id, customer_name, phone, sms_opt_out (+ balance, days for owes).
     * @return array{error:?string, rows:array}
     */
    function smsBulkAudience(PDO $pdo, array $in): array
    {
        $who = (string)($in['who'] ?? '');
        if (!in_array($who, ['all', 'owes', 'bought', 'group', 'picked'], true)) return ['error' => 'Choose who gets the message.', 'rows' => []];
        $shop = (int)($in['warehouse_id'] ?? 0);
        if ($shop > 0 && !userCan('warehouse', $shop)) return ['error' => 'You cannot send for that shop.', 'rows' => []];
        $minDays = ($in['min_days'] ?? '') === '' ? null : (int)$in['min_days'];
        $maxDays = ($in['max_days'] ?? '') === '' ? null : (int)$in['max_days'];
        if (($minDays !== null && ($minDays < 0 || $minDays > 3650)) || ($maxDays !== null && ($maxDays < 0 || $maxDays > 3650)) || ($minDays !== null && $maxDays !== null && $minDays > $maxDays)) {
            return ['error' => 'Days owed: from 0 to 3650, and "from" not above "to".', 'rows' => []];
        }
        $custScope = scopeFilterSqlNullable('project', 'c');
        $shopScope = scopeFilterSql('warehouse', 's');   // '' when the user sees every shop
        $base = "SELECT c.customer_id, c.customer_name, COALESCE(NULLIF(TRIM(c.mobile), ''), c.phone) AS phone, COALESCE(c.sms_opt_out, 0) AS sms_opt_out
                   FROM customers c WHERE c.status <> 'deleted'" . $custScope;
        // Customers tied to a shop: chosen shop, or the user's shops when the user does not see them all.
        $boughtIn = static function (string $extra = '') use ($shop, $shopScope): string {
            if ($shop <= 0 && $shopScope === '' && $extra === '') return '';
            return " AND EXISTS (SELECT 1 FROM pos_sales s WHERE s.customer_id = c.customer_id AND s.sale_status <> 'voided'"
                 . ($shop > 0 ? ' AND s.warehouse_id = ' . $shop : '') . $shopScope . $extra . ')';
        };
        $rows = [];
        try {
            if ($who === 'all') {
                $rows = $pdo->query($base . $boughtIn() . ' ORDER BY c.customer_name')->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($who === 'bought') {
                $n = (int)($in['bought_days'] ?? 0);
                if ($n < 1 || $n > 3650) return ['error' => 'Bought in the last: a number of days from 1 to 3650.', 'rows' => []];
                $since = " AND s.sale_date >= CURDATE() - INTERVAL $n DAY";
                $sql = $base . " AND (EXISTS (SELECT 1 FROM pos_sales s WHERE s.customer_id = c.customer_id AND s.sale_status <> 'voided' AND s.is_return_sale = 0$since"
                     . ($shop > 0 ? ' AND s.warehouse_id = ' . $shop : '') . $shopScope . ')';
                if (smsBulkHasInvoices()) {
                    $invScope = scopeFilterSql('warehouse', 'i');
                    $sql .= " OR EXISTS (SELECT 1 FROM invoices i WHERE i.customer_id = c.customer_id AND i.status IN ('approved','sent','partial','paid','overdue')
                                         AND i.invoice_date >= CURDATE() - INTERVAL $n DAY" . ($shop > 0 ? ' AND i.warehouse_id = ' . $shop : '') . $invScope . ')';
                }
                $rows = $pdo->query($sql . ') ORDER BY c.customer_name')->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($who === 'group') {
                $g = (int)($in['group_id'] ?? 0);
                if ($g <= 0) return ['error' => 'Choose a customer group.', 'rows' => []];
                $st = $pdo->prepare($base . ' AND c.customer_id IN (SELECT m.customer_id FROM customer_group_customers m WHERE m.group_id = ?)' . $boughtIn() . ' ORDER BY c.customer_name');
                $st->execute([$g]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            } elseif ($who === 'picked') {
                $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['customer_ids'] ?? [])), fn($v) => $v > 0)));
                if (!$ids) return ['error' => 'Choose the customers.', 'rows' => []];
                if (count($ids) > 500) return ['error' => 'Hand-picked: at most 500 customers; use a group for more.', 'rows' => []];
                $rows = $pdo->query($base . ' AND c.customer_id IN (' . implode(',', $ids) . ')' . $boughtIn() . ' ORDER BY c.customer_name')->fetchAll(PDO::FETCH_ASSOC);
            } else {   // owes
                require_once __DIR__ . '/pos_credit_aging.php';
                $owed = [];
                $scopeSql = ($shop > 0 ? ' AND s.warehouse_id = ' . $shop : '') . $shopScope;
                foreach (posCreditOpenSales($pdo, null, $scopeSql) as $s) {
                    if (empty($s['customer_id']) || $s['balance_due'] <= 0.01) continue;
                    $cid = (int)$s['customer_id'];
                    $owed[$cid]['balance'] = ($owed[$cid]['balance'] ?? 0) + (float)$s['balance_due'];
                    $owed[$cid]['days'] = max($owed[$cid]['days'] ?? 0, (int)$s['days_elapsed']);
                }
                if (smsBulkHasInvoices()) {
                    $inv = $pdo->query("SELECT i.customer_id, i.grand_total - COALESCE(i.paid_amount, 0) AS balance, GREATEST(DATEDIFF(CURDATE(), i.due_date), 0) AS days
                                          FROM invoices i WHERE i.status IN ('approved','sent','partial','overdue') AND i.grand_total - COALESCE(i.paid_amount, 0) > 0.01
                                           AND i.due_date < CURDATE()" . ($shop > 0 ? ' AND i.warehouse_id = ' . $shop : '') . scopeFilterSql('warehouse', 'i'))->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($inv as $r) {
                        $cid = (int)$r['customer_id'];
                        if ($cid <= 0) continue;
                        $owed[$cid]['balance'] = ($owed[$cid]['balance'] ?? 0) + (float)$r['balance'];
                        $owed[$cid]['days'] = max($owed[$cid]['days'] ?? 0, (int)$r['days']);
                    }
                }
                $owed = array_filter($owed, fn($o) => ($minDays === null || $o['days'] >= $minDays) && ($maxDays === null || $o['days'] <= $maxDays));
                if ($owed) {
                    foreach ($pdo->query($base . ' AND c.customer_id IN (' . implode(',', array_map('intval', array_keys($owed))) . ') ORDER BY c.customer_name')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                        $o = $owed[(int)$r['customer_id']];
                        $r['balance'] = round($o['balance'], 2);
                        $r['days'] = (int)$o['days'];
                        $rows[] = $r;
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('smsBulkAudience: ' . $e->getMessage());
            return ['error' => 'The customer list could not be read.', 'rows' => []];
        }
        if (count($rows) > BMS_SMS_BULK_MAX) return ['error' => 'Too many customers in one batch (' . number_format(count($rows)) . '; at most ' . number_format(BMS_SMS_BULK_MAX) . '). Narrow the list.', 'rows' => []];
        return ['error' => null, 'rows' => $rows];
    }
}

if (!function_exists('smsBulkHasInvoices')) {
    /** Invoices are Smart BMS: never in a Smart POS company's audience. */
    function smsBulkHasInvoices(): bool
    {
        return !smsIsSmartPos();
    }
}

if (!function_exists('smsBulkPreview')) {
    /**
     * @return array{ok:bool, error:?string, matched:int, recipients:int, skipped:array{no_phone:int, invalid:int, opted_out:int},
     *               parts:int, parts_max:int, price:?float, cost:?float, balance:?int, balance_after:?int, refusal:?string,
     *               samples:array, targets:array}  targets: [customer_id, phone, text, parts] — never sent to the browser
     */
    function smsBulkPreview(PDO $pdo, array $in): array
    {
        $out = ['ok' => false, 'error' => null, 'matched' => 0, 'recipients' => 0, 'skipped' => ['no_phone' => 0, 'invalid' => 0, 'opted_out' => 0],
                'parts' => 0, 'parts_max' => 0, 'price' => null, 'cost' => null, 'balance' => null, 'balance_after' => null,
                'refusal' => null, 'samples' => [], 'targets' => []];
        $text = trim(str_replace("\r\n", "\n", (string)($in['body'] ?? '')));
        if ($text === '') { $out['error'] = 'Write the message first.'; return $out; }
        if (mb_strlen($text) > 1500) { $out['error'] = 'The message is too long.'; return $out; }
        $who = (string)($in['who'] ?? '');
        preg_match_all('/\{([a-z_]+)\}/', $text, $m);
        $unknown = array_diff(array_unique($m[1]), smsBulkPlaceholders($who));
        if ($unknown) {
            $out['error'] = 'These placeholders cannot be filled for this list: {' . implode('}, {', $unknown) . '}. Fix the text — nothing is sent with blanks.';
            return $out;
        }
        $a = smsBulkAudience($pdo, $in);
        if ($a['error'] !== null) { $out['error'] = $a['error']; return $out; }
        $out['matched'] = count($a['rows']);
        $tid = smsCurrentTenantId();
        $company = smsCompanyDisplayName($pdo);
        foreach ($a['rows'] as $r) {
            $phone = trim((string)$r['phone']);
            if ($phone === '') { $out['skipped']['no_phone']++; continue; }
            $msisdn = smsNormalizeMsisdn($phone);
            if ($msisdn === '') { $out['skipped']['invalid']++; continue; }
            if ((int)$r['sms_opt_out'] === 1) { $out['skipped']['opted_out']++; continue; }
            $vars = ['customer_name' => (string)$r['customer_name'], 'company_name' => $company];
            if ($who === 'owes') { $vars['balance'] = smsMoney((float)$r['balance']); $vars['days'] = (string)(int)$r['days']; }
            $body = $text;
            foreach ($vars as $k => $v) $body = str_replace('{' . $k . '}', $v, $body);
            $asSent = $tid !== null ? smsWalletSender($tid, 'manual', $body)[1] : $body;
            $parts = max(1, (int)smsSegments($asSent)['segments']);
            $out['targets'][] = ['customer_id' => (int)$r['customer_id'], 'phone' => $msisdn, 'text' => $body, 'parts' => $parts];
            $out['parts'] += $parts;
            $out['parts_max'] = max($out['parts_max'], $parts);
            if (count($out['samples']) < 3) $out['samples'][] = ['to' => smsMaskNumber($msisdn), 'name' => (string)$r['customer_name'], 'text' => $asSent, 'parts' => $parts];
        }
        $out['recipients'] = count($out['targets']);
        if ($out['parts_max'] > smsMaxParts()) $out['refusal'] = 'The longest message is ' . $out['parts_max'] . ' SMS; at most ' . smsMaxParts() . ' per message.';
        if ($out['recipients'] === 0 && $out['refusal'] === null) $out['refusal'] = 'Nobody to send to: every match is skipped (see why above).';
        if ($tid !== null) {
            $acct = smsWalletAccount($tid);
            $out['price'] = (float)($acct['price'] ?? smsWalletSetting('sms_default_price'));
            $out['cost'] = round($out['parts'] * $out['price'], 2);
            $out['balance'] = smsWalletBalance($tid);
            $out['balance_after'] = $out['balance'] - $out['parts'];
            if ($out['refusal'] === null) {
                $later = ($in['when'] ?? 'now') === 'later';
                // A later send is checked again when it is created; today's ceiling only counts for a send now.
                $why = $later ? (smsWalletRefusalBeforeHold($tid, 'manual', 'bulk_sms') ?? ($out['parts'] > $out['balance']
                        ? 'Not enough SMS: this needs ' . number_format($out['parts']) . ', the balance is ' . number_format($out['balance']) . ' (' . number_format($out['parts'] - $out['balance']) . ' short). Ask your provider for more SMS.' : null))
                       : smsWalletBatchRefusal($tid, $out['parts'], 'bulk_sms');
                if ($why) $out['refusal'] = $why;
            }
        } elseif ($out['refusal'] === null) {
            $out['refusal'] = smsSendingRefusal('bulk_sms') ?? 'SMS is available only to companies registered on the platform.';
        }
        $out['ok'] = true;
        return $out;
    }
}

if (!function_exists('smsBulkCreate')) {
    /**
     * Preview again, then queue. $in: audience fields, body, when ('now'|'later'), send_at (for later), campaign_id,
     * expect_parts (the total the user saw). Only between 08:00 and 20:00 EAT.
     * @return array{ok:bool, message:string, batch:?string, queued:int, failed:int}
     */
    function smsBulkCreate(PDO $pdo, array $in, int $userId): array
    {
        $res = ['ok' => false, 'message' => '', 'batch' => null, 'queued' => 0, 'failed' => 0];
        $now = ($in['when'] ?? 'now') !== 'later';
        if ($now) {
            $ts = time();
            if (!smsBulkHoursOk($ts)) { $res['message'] = 'Bulk SMS go only between 08:00 and 20:00 (East Africa Time). Schedule it for a time in those hours.'; return $res; }
        } else {
            $raw = trim(str_replace('T', ' ', (string)($in['send_at'] ?? '')));
            $ts = $raw !== '' ? (new DateTimeImmutable($raw, new DateTimeZone(BMS_SMS_TZ)))->getTimestamp() : false;
            if (!$ts) { $res['message'] = 'Choose the date and time to send.'; return $res; }
            if ($ts < time() - 60) { $res['message'] = 'That time has passed.'; return $res; }
            if ($ts > time() + 30 * 86400) { $res['message'] = 'Schedule at most 30 days ahead.'; return $res; }
            if (!smsBulkHoursOk($ts)) { $res['message'] = 'Bulk SMS go only between 08:00 and 20:00 (East Africa Time). Choose a time in those hours.'; return $res; }
        }
        $campaign = (int)($in['campaign_id'] ?? 0);
        if ($campaign > 0 && !in_array($campaign, array_map('intval', array_column(smsBulkCampaigns($pdo), 'campaign_id')), true)) {
            $res['message'] = 'That campaign is not open.'; return $res;
        }
        $pv = smsBulkPreview($pdo, $in);
        if ($pv['error'] !== null) { $res['message'] = $pv['error']; return $res; }
        if ($pv['refusal'] !== null) { $res['message'] = $pv['refusal']; return $res; }
        if ((string)($in['expect_parts'] ?? '') !== (string)$pv['parts']) {
            $res['message'] = 'The list or the cost changed since your preview (now ' . number_format($pv['recipients']) . ' customers, ' . number_format($pv['parts']) . ' SMS). Preview again before sending.';
            return $res;
        }
        $batch = date('ymdHis') . bin2hex(random_bytes(3));
        $delay = $now ? 0 : max(0, $ts - time());
        $shop = (int)($in['warehouse_id'] ?? 0);
        foreach ($pv['targets'] as $t) {
            $id = queueSms($pdo, $t['phone'], $t['text'], ['context_type' => 'bulk_sms', 'context_id' => $campaign > 0 ? $campaign : null,
                'customer_id' => $t['customer_id'], 'warehouse_id' => $shop > 0 ? $shop : null, 'created_by' => $userId,
                'dedupe_key' => 'bulk:' . $batch . ':' . $t['customer_id'], 'delay_seconds' => $delay]);
            if ($id > 0) $res['queued']++; else $res['failed']++;
        }
        $res['ok'] = $res['queued'] > 0;
        $res['batch'] = $batch;
        $res['message'] = $res['ok']
            ? ($now ? number_format($res['queued']) . ' SMS queued — they go out within a minute.' : number_format($res['queued']) . ' SMS scheduled for ' . (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(BMS_SMS_TZ))->format('d/m/Y H:i') . '.')
              . ($res['failed'] ? ' ' . $res['failed'] . ' could not be queued: ' . sms_last_error() : '')
            : 'Nothing was queued: ' . sms_last_error();
        return $res;
    }
}

if (!function_exists('smsBulkBatches')) {
    /** Recent batches (an admin sees all; others their own): counts per status, when, campaign. */
    function smsBulkBatches(PDO $pdo, int $limit = 50): array
    {
        try {
            $own = isAdmin() ? '' : ' AND o.created_by = ' . (int)($_SESSION['user_id'] ?? 0);
            $rows = $pdo->query("SELECT SUBSTRING_INDEX(o.dedupe_key, ':', 2) AS batch, MIN(o.created_at) AS created_at, MAX(o.next_attempt_at) AS send_at,
                                        COUNT(*) AS total, SUM(o.status = 'sent') AS sent, SUM(o.status = 'failed') AS failed,
                                        SUM(o.status IN ('queued','sending')) AS waiting, SUM(o.status = 'cancelled') AS cancelled,
                                        SUM(COALESCE(o.segments, 1)) AS parts, MAX(o.context_id) AS campaign_id, MAX(o.created_by) AS created_by,
                                        MAX(CONCAT_WS(' ', u.first_name, u.last_name)) AS sent_by
                                   FROM sms_outbox o LEFT JOIN users u ON u.user_id = o.created_by
                                  WHERE o.context_type = 'bulk_sms' AND o.dedupe_key LIKE 'bulk:%'$own
                                  GROUP BY batch ORDER BY created_at DESC LIMIT " . max(1, min(200, $limit)))->fetchAll(PDO::FETCH_ASSOC);
            $names = array_column(smsBulkCampaigns($pdo), 'campaign_name', 'campaign_id');
            foreach ($rows as &$r) { $r['batch'] = substr((string)$r['batch'], 5); $r['campaign'] = $names[(int)$r['campaign_id']] ?? null; }
            return $rows;
        } catch (Throwable $e) {
            error_log('smsBulkBatches: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('smsBulkCancel')) {
    /** Cancel a batch's messages still waiting to be sent (own batch, unless admin). */
    function smsBulkCancel(PDO $pdo, string $batch, int $userId): array
    {
        if (!preg_match('/^[0-9a-f]{12,30}$/', $batch)) return ['ok' => false, 'message' => 'Unknown batch.'];
        $own = isAdmin() ? '' : ' AND created_by = ' . $userId;
        $u = $pdo->prepare("UPDATE sms_outbox SET status = 'cancelled', next_attempt_at = NULL, last_error = 'Cancelled before sending.'
                             WHERE context_type = 'bulk_sms' AND dedupe_key LIKE ? AND status = 'queued'$own");
        $u->execute(['bulk:' . $batch . ':%']);
        $n = $u->rowCount();
        return $n > 0 ? ['ok' => true, 'message' => number_format($n) . ' waiting SMS cancelled.', 'cancelled' => $n]
                      : ['ok' => false, 'message' => 'Nothing left to cancel in that batch.'];
    }
}
