<?php
/**
 * core/sms_notices.php — platform notices to company owners by SMS (sms_plan.md section F, phase 7).
 *
 * Paid from BJP's reserve (tenant 0), never from the company's SMS (A4); every notice is OFF until the super admin
 * switches it on (A5); the reserve's monthly cap stops them (A17). Each notice goes once per step: the control table
 * sms_notices has UNIQUE (tenant_id, event, period_key), and its row id is the message's outbox id in the wallet.
 * Sent to the owner's phone (tenants.owner_phone; else owner_email when it holds a phone number, as signups often do).
 * Password resets and invites are never sent this way.
 *
 * Direct: approved (approveBmsTenant), sms_received (smsWalletGive), sms_low (smsWalletSend → smsNoticeLowCheck),
 * request_decided (smsRequestDecide). Scanned hourly by the SMS worker, 08:00-19:59: subscription_ending,
 * access_stopped, payment_recorded (scanned so an SMS never goes out while a payment transaction is still open).
 */
require_once __DIR__ . '/sms_wallet.php';

if (!function_exists('smsNoticeCatalogue')) {
    /** event => [label, en, sw]. {company} {days} {date} {amount} {parts} {balance} {name} {note} */
    function smsNoticeCatalogue(): array
    {
        return [
            'approved'            => ['Company approved',
                'Your Smart BMS account for {company} is approved. Your free trial starts today.',
                'Akaunti ya Smart BMS ya {company} imeidhinishwa. Majaribio ya bure yanaanza leo.'],
            'subscription_ending' => ['Subscription ending',
                'BMS: access for {company} ends {when} ({date}). Please renew to keep working.',
                'BMS: huduma ya {company} inaisha {when} ({date}). Tafadhali lipia ili kuendelea.'],
            'access_stopped'      => ['Access stopped',
                'BMS: access for {company} has stopped. Please contact BJP Technologies to continue.',
                'BMS: huduma ya {company} imesimama. Tafadhali wasiliana na BJP Technologies kuendelea.'],
            'payment_recorded'    => ['Payment recorded',
                'BMS: payment of TSh {amount} for {company} received. Access runs to {date}. Thank you.',
                'BMS: malipo ya TSh {amount} ya {company} yamepokelewa. Huduma hadi {date}. Asante.'],
            'sms_received'        => ['SMS received',
                'BMS: {parts} SMS added for {company}. Balance: {balance} SMS.',
                'BMS: SMS {parts} zimeongezwa kwa {company}. Salio: SMS {balance}.'],
            'sms_low'             => ['SMS running low',
                'BMS: {company} has {balance} SMS left. Ask for more SMS in BMS > SMS.',
                'BMS: {company} imebakiwa na SMS {balance}. Omba SMS zaidi kwenye BMS > SMS.'],
            'request_decided'     => ['SMS request answered',
                'BMS: your request ({name}) was {result}. {note}',
                'BMS: ombi lako ({name}) {result}. {note}'],
        ];
    }
}

if (!function_exists('smsNoticeSettingDefaults')) {
    function smsNoticeSettingDefaults(): array
    {
        $d = ['sms_notice_lang' => 'sw', 'sms_notice_subscription_days' => '1,0'];
        foreach (array_keys(smsNoticeCatalogue()) as $e) $d['sms_notice_' . $e] = '0';
        return $d;
    }
}

if (!function_exists('smsNoticeSetting')) {
    function smsNoticeSetting(string $key): string
    {
        $v = smsPlatformSettingGet($key);
        return ($v === null || trim($v) === '') ? (smsNoticeSettingDefaults()[$key] ?? '') : trim($v);
    }
}

if (!function_exists('smsNoticeOn')) {
    function smsNoticeOn(string $event): bool
    {
        return isset(smsNoticeCatalogue()[$event]) && smsNoticeSetting('sms_notice_' . $event) === '1';
    }
}

if (!function_exists('smsNoticeSubscriptionDays')) {
    /** Days before the end (0 = the day) a "subscription ending" notice goes, from 7, 3, 1, 0. */
    function smsNoticeSubscriptionDays(): array
    {
        $d = array_values(array_intersect([7, 3, 1, 0], array_map('intval', preg_split('/[\s,]+/', smsNoticeSetting('sms_notice_subscription_days')) ?: [])));
        return $d;
    }
}

if (!function_exists('smsNoticeOwnerPhone')) {
    /** The owner's phone in international form, or ''. */
    function smsNoticeOwnerPhone(array $t): string
    {
        foreach ([(string)($t['owner_phone'] ?? ''), (string)($t['owner_email'] ?? '')] as $raw) {
            $raw = trim($raw);
            if ($raw === '' || strpos($raw, '@') !== false) continue;
            $n = smsNormalizeMsisdn($raw);
            if ($n !== '') return $n;
        }
        return '';
    }
}

if (!function_exists('smsNoticeSend')) {
    /**
     * Send one notice to a company's owner, once for ($tenantId, $event, $periodKey).
     * Returns 'off' · 'no_company' · 'no_phone' · 'duplicate' · 'sent' · 'refused' (reserve empty, cap, platform off) ·
     * 'failed' · 'error'. Never throws.
     */
    function smsNoticeSend(int $tenantId, string $event, string $periodKey, array $vars = []): string
    {
        try {
            if (!smsNoticeOn($event)) return 'off';
            $ctl = getControlPdo();
            // Never inside someone's open control transaction: the send is an HTTP call, and a rollback would keep
            // no record of an SMS that went out.
            if ($ctl->inTransaction()) { error_log("smsNoticeSend($tenantId, $event): skipped inside an open transaction"); return 'error'; }
            $st = $ctl->prepare("SELECT id, company_name, owner_phone, owner_email, status FROM tenants WHERE id = ?");
            $st->execute([$tenantId]);
            $t = $st->fetch(PDO::FETCH_ASSOC);
            if (!$t || $t['status'] === 'deleted') return 'no_company';
            $msisdn = smsNoticeOwnerPhone($t);
            if ($msisdn === '') return 'no_phone';

            $ins = $ctl->prepare("INSERT IGNORE INTO sms_notices (tenant_id, event, period_key, recipient_masked, status) VALUES (?, ?, ?, ?, 'sending')");
            $ins->execute([$tenantId, $event, mb_substr($periodKey, 0, 64), smsMaskNumber($msisdn)]);
            if ($ins->rowCount() === 0) return 'duplicate';
            $noticeId = (int)$ctl->lastInsertId();

            $cat = smsNoticeCatalogue()[$event];
            $tpl = smsNoticeSetting('sms_notice_lang') === 'en' ? $cat[1] : $cat[2];
            $vars += ['company' => (string)$t['company_name']];
            $body = $tpl;
            foreach ($vars as $k => $v) $body = str_replace('{' . $k . '}', (string)$v, $body);
            $body = trim((string)preg_replace('/\s{2,}/', ' ', (string)preg_replace('/\{[a-z_]+\}/', '', $body)));

            $r = smsWalletSend(0, $msisdn, $body, ['outbox_id' => $noticeId, 'context_type' => 'platform_notice:' . $event]);
            $status = $r['ok'] ? 'sent' : (($r['status'] ?? '') === 'unknown' ? 'unknown' : (($r['status'] ?? '') === 'refused' ? 'refused' : 'failed'));
            if ($status === 'refused' || ($status === 'failed' && empty($r['final']))) {
                // Nothing went out (reserve empty, monthly cap, platform off, NextSMS paused): free the step so a
                // later run can still send it once the cause is fixed. A final rejection keeps its row (no hourly retry).
                $ctl->prepare('DELETE FROM sms_notices WHERE id = ?')->execute([$noticeId]);
                error_log("smsNoticeSend($tenantId, $event): not sent — " . (string)$r['error']);
                return $status === 'refused' ? 'refused' : 'failed';
            }
            $ctl->prepare('UPDATE sms_notices SET status = ?, reason = ?, parts = ?, cost = ? WHERE id = ?')
                ->execute([$status, $r['ok'] ? null : mb_substr((string)$r['error'], 0, 255), $r['parts'] ?? null, $r['charge'] ?? null, $noticeId]);
            return $status === 'unknown' ? 'sent' : $status;
        } catch (Throwable $e) {
            error_log("smsNoticeSend($tenantId, $event): " . $e->getMessage());
            return 'error';
        }
    }
}

if (!function_exists('smsNoticeLowCheck')) {
    /**
     * Called by the wallet after a company paid for a message: when this payment took the balance from above the
     * company's low level to at or below it, tell the owner — once per refill (the period is the last credit).
     */
    function smsNoticeLowCheck(int $tenantId, int $before, int $after): string
    {
        try {
            if ($tenantId <= 0) return 'off';
            $low = (int)(smsWalletAccount($tenantId)['low_threshold'] ?? 0);
            if ($low <= 0 || !($before > $low && $after <= $low)) return 'off';
            $st = getControlPdo()->prepare("SELECT COALESCE(MAX(id), 0) FROM sms_ledger WHERE tenant_id = ? AND type = 'credit'");
            $st->execute([$tenantId]);
            return smsNoticeSend($tenantId, 'sms_low', 'after_credit=' . (int)$st->fetchColumn(), ['balance' => number_format($after)]);
        } catch (Throwable $e) {
            error_log('smsNoticeLowCheck: ' . $e->getMessage());
            return 'error';
        }
    }
}

if (!function_exists('smsNoticesScan')) {
    /**
     * Subscription ending, access stopped, payment recorded — at most once an hour, 08:00-19:59, only for notices
     * that are on. $force skips the hour gates (tests, by hand). Returns counts per event and why it did not run.
     */
    function smsNoticesScan(bool $force = false): array
    {
        $out = ['ran' => false, 'subscription_ending' => 0, 'access_stopped' => 0, 'payment_recorded' => 0, 'reason' => ''];
        $on = array_filter(['subscription_ending', 'access_stopped', 'payment_recorded'], 'smsNoticeOn');
        if (!$on) { $out['reason'] = 'off'; return $out; }
        if (!$force) {
            $h = (int)date('G');
            if ($h < 8 || $h >= 20) { $out['reason'] = 'outside sending hours'; return $out; }
            $key = date('Y-m-d H');
            if (smsPlatformSettingGet('sms_notice_scan_hour') === $key) { $out['reason'] = 'already ran this hour'; return $out; }
            smsPlatformSettingPut('sms_notice_scan_hour', $key);
        }
        $out['ran'] = true;
        $ctl = getControlPdo();
        require_once __DIR__ . '/tenant_lifecycle_policy.php';

        if (in_array('subscription_ending', $on, true)) {
            $steps = smsNoticeSubscriptionDays();
            $rows = $ctl->query("SELECT id, status, trial_ends_at, subscription_ends_at, unsubscribed_at FROM tenants
                                  WHERE (status = 'trial' AND trial_ends_at IS NOT NULL AND DATE(trial_ends_at) BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY)
                                     OR (status = 'active' AND subscription_ends_at IS NOT NULL AND subscription_ends_at BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY)")
                       ->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $t) {
                if (!empty($t['unsubscribed_at'])) continue;
                $days = tenantDaysRemaining($t);
                if ($days === null || !in_array($days, $steps, true)) continue;
                $end = substr((string)tenantAccessEndsAt($t), 0, 10);
                $sw = smsNoticeSetting('sms_notice_lang') !== 'en';
                $when = $days === 0 ? ($sw ? 'leo' : 'today') : ($days === 1 ? ($sw ? 'kesho' : 'tomorrow') : ($sw ? "baada ya siku $days" : "in $days days"));
                $r = smsNoticeSend((int)$t['id'], 'subscription_ending', "end=$end;d=$days", ['when' => $when, 'days' => $days, 'date' => date('d/m/Y', strtotime($end))]);
                if ($r === 'sent') $out['subscription_ending']++;
                if ($r === 'refused') break;
            }
        }
        if (in_array('access_stopped', $on, true)) {
            $rows = $ctl->query("SELECT id, suspended_at FROM tenants WHERE status = 'suspended' AND suspended_at >= NOW() - INTERVAL 2 DAY
                                    AND COALESCE(suspension_reason, '') IN ('trial_expired', 'subscription_expired', 'manual')")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $t) {
                $r = smsNoticeSend((int)$t['id'], 'access_stopped', 'at=' . $t['suspended_at']);
                if ($r === 'sent') $out['access_stopped']++;
                if ($r === 'refused') break;
            }
        }
        if (in_array('payment_recorded', $on, true)) {
            $rows = $ctl->query("SELECT p.id, p.tenant_id, p.amount_tzs, p.ends_at FROM tenant_payments p JOIN tenants t ON t.id = p.tenant_id
                                  WHERE p.recorded_at >= NOW() - INTERVAL 2 DAY AND t.status IN ('active','trial') ORDER BY p.id")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $p) {
                $r = smsNoticeSend((int)$p['tenant_id'], 'payment_recorded', 'payment=' . $p['id'],
                                   ['amount' => number_format((float)$p['amount_tzs']), 'date' => date('d/m/Y', strtotime((string)$p['ends_at']))]);
                if ($r === 'sent') $out['payment_recorded']++;
                if ($r === 'refused') break;
            }
        }
        return $out;
    }
}

if (!function_exists('smsNoticeSaveSettings')) {
    /** Super admin: switches, the days for "subscription ending", the language. All-or-nothing. */
    function smsNoticeSaveSettings(array $in): array
    {
        $lang = (string)($in['sms_notice_lang'] ?? 'sw');
        if (!in_array($lang, ['en', 'sw'], true)) return ['ok' => false, 'message' => 'Notice language: English or Swahili.'];
        $days = is_array($in['sms_notice_subscription_days'] ?? null) ? array_map('intval', $in['sms_notice_subscription_days']) : [];
        if (array_diff($days, [7, 3, 1, 0])) return ['ok' => false, 'message' => 'Subscription reminder days: 7, 3, 1 or 0.'];
        $on = is_array($in['notices'] ?? null) ? array_map('strval', $in['notices']) : [];
        if (array_diff($on, array_keys(smsNoticeCatalogue()))) return ['ok' => false, 'message' => 'Unknown notice.'];
        if (in_array('subscription_ending', $on, true) && !$days) return ['ok' => false, 'message' => 'Choose at least one day for the subscription reminder, or switch it off.'];
        foreach (array_keys(smsNoticeCatalogue()) as $e) smsPlatformSettingPut('sms_notice_' . $e, in_array($e, $on, true) ? '1' : '0');
        smsPlatformSettingPut('sms_notice_lang', $lang);
        rsort($days);
        smsPlatformSettingPut('sms_notice_subscription_days', implode(',', array_unique($days)));
        return ['ok' => true, 'message' => 'Notice settings saved.' . ($on && (int)smsWalletSetting('sms_reserve_monthly_cap') <= 0
            ? ' Note: the reserve monthly limit is 0, so no notice can go out until you raise it.' : '')];
    }
}

if (!function_exists('smsNoticeList')) {
    /** Recent notices for the super admin (masked numbers, never texts). */
    function smsNoticeList(int $limit = 200): array
    {
        $limit = max(1, min(1000, $limit));
        return getControlPdo()->query("SELECT n.*, t.company_name FROM sms_notices n LEFT JOIN tenants t ON t.id = n.tenant_id
                                        ORDER BY n.id DESC LIMIT $limit")->fetchAll(PDO::FETCH_ASSOC);
    }
}
