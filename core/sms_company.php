<?php
/**
 * core/sms_company.php — the company's own view of platform SMS (sms_plan.md phase 5).
 *
 * What a company may see about its SMS: switched on or not (the super admin decides), balance, price, sender,
 * this month's use, its requests; and its own full message log (texts and numbers — the company's data, kept in its
 * own database). It can never change a balance: requests go to the super admin.
 */
require_once __DIR__ . '/sms_wallet.php';
require_once __DIR__ . '/sms_admin.php';
require_once __DIR__ . '/sms_events.php';

if (!function_exists('smsCompanyStatus')) {
    /** Everything the SMS page header shows. Never throws: a control DB problem shows as "not available". */
    function smsCompanyStatus(): array
    {
        $out = ['available' => false, 'tenant_id' => null, 'enabled' => false, 'balance' => 0, 'price' => 0.0, 'sender' => BMS_SMS_DEFAULT_SENDER,
                'own_sender' => false, 'prefix' => '', 'low_threshold' => 100, 'given' => 0, 'low' => false, 'month_parts' => 0, 'month_tzs' => 0.0,
                'pending' => [], 'test_mode' => true, 'reason' => ''];
        try {
            $tid = smsCurrentTenantId();
            if ($tid === null) { $out['reason'] = t('SMS is available only to companies registered on the platform.'); return $out; }
            $a = smsWalletAccount($tid);
            $ctl = getControlPdo();
            $m = $ctl->prepare("SELECT COALESCE(SUM(COALESCE(parts, parts_held)), 0) AS parts, COALESCE(SUM(COALESCE(parts, parts_held) * price), 0) AS tzs
                                  FROM sms_messages WHERE tenant_id = ? AND paid_by = tenant_id AND status IN ('sent','delivered','undelivered')
                                   AND created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')");
            $m->execute([$tid]);
            $mm = $m->fetch(PDO::FETCH_ASSOC);
            $company = smsWalletCompanyName($tid);
            // SMS given to the company all time, net of reversals: the base of the "SMS left" bar.
            $g = $ctl->prepare("SELECT COALESCE(SUM(parts), 0) FROM sms_ledger WHERE tenant_id = ? AND type IN ('credit','reversal','adjustment')");
            $g->execute([$tid]);
            $out = array_merge($out, [
                'available'     => true,
                'tenant_id'     => $tid,
                'enabled'       => (int)$a['enabled'] === 1,
                'balance'       => smsWalletBalance($tid),
                'price'         => (float)$a['price'],
                'sender'        => $a['sender_name'] ?: BMS_SMS_DEFAULT_SENDER,
                'own_sender'    => (bool)$a['sender_name'],
                'prefix'        => $a['sender_name'] ? '' : ($company !== '' ? $company . ': ' : ''),
                'low_threshold' => (int)$a['low_threshold'],
                'given'         => max(0, (int)$g->fetchColumn()),
                'month_parts'   => (int)$mm['parts'],
                'month_tzs'     => (float)$mm['tzs'],
                'pending'       => smsRequestList(['tenant_id' => $tid], 20),
                'test_mode'     => smsPlatformMode() !== 'live',
            ]);
            $out['low'] = $out['enabled'] && $out['balance'] <= $out['low_threshold'];
            if (!$out['enabled']) $out['reason'] = t('SMS are not switched on for your company yet. Ask for SMS below and your provider will switch them on.');
        } catch (Throwable $e) {
            error_log('smsCompanyStatus: ' . $e->getMessage());
            $out['reason'] = t('SMS information is not available right now. Try again later.');
        }
        return $out;
    }
}

if (!function_exists('smsCompanyPreview')) {
    /** What a message will cost: text as sent (prefix included), parts, characters, TSh. */
    function smsCompanyPreview(string $body, ?int $tenantId = null): array
    {
        $tenantId = $tenantId ?? smsCurrentTenantId();
        $asSent = $tenantId ? smsWalletTextAsSent($tenantId, $body) : $body;
        $seg = smsSegments($asSent);
        $price = $tenantId ? (float)smsWalletAccount($tenantId)['price'] : 0.0;
        return ['text' => $asSent, 'parts' => (int)$seg['segments'], 'chars' => mb_strlen($asSent),
                'unicode' => ($seg['encoding'] ?? 'GSM-7') !== 'GSM-7', 'cost' => round($seg['segments'] * $price, 2),
                'too_long' => $seg['segments'] > smsMaxParts()];
    }
}

if (!function_exists('smsCompanyLog')) {
    /**
     * The company's message log, newest first. A user who is not an admin sees the messages they sent and those of
     * the shops they work in. Filters: status, from, to (Y-m-d), q (number or text).
     */
    function smsCompanyLog(PDO $pdo, array $f = [], int $limit = 500): array
    {
        $where = ['1=1']; $args = [];
        if (in_array($f['status'] ?? '', ['queued', 'sending', 'sent', 'failed', 'cancelled'], true)) { $where[] = 'o.status = ?'; $args[] = $f['status']; }
        foreach (['from' => '>=', 'to' => '<'] as $k => $op) {
            $d = (string)($f[$k] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false) {
                $where[] = "o.created_at $op ?";
                $args[] = $k === 'to' ? date('Y-m-d', strtotime($d . ' +1 day')) : $d;
            }
        }
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') { $where[] = '(o.recipient LIKE ? OR o.body LIKE ? OR c.customer_name LIKE ?)'; $args[] = "%$q%"; $args[] = "%$q%"; $args[] = "%$q%"; }
        $scope = '';
        if (!isAdmin()) {
            $uid = (int)($_SESSION['user_id'] ?? 0);
            $wh = function_exists('scopeFilterSqlNullable') ? scopeFilterSqlNullable('warehouse', 'o') : ' AND 0 ';
            // Own sends always; other rows only when they belong to one of the user's shops (not company-wide ones).
            $scope = " AND (o.created_by = $uid OR (o.warehouse_id IS NOT NULL" . $wh . '))';
        }
        $limit = max(1, min(2000, $limit));
        $st = $pdo->prepare("SELECT o.id, o.recipient, o.body, o.status, o.attempts, o.segments, o.cost, o.delivery_status, o.context_type,
                                    o.context_id, o.customer_id, o.warehouse_id, o.last_error, o.created_at, o.sent_at, o.created_by,
                                    c.customer_name, CONCAT_WS(' ', u.first_name, u.last_name) AS sent_by
                               FROM sms_outbox o
                          LEFT JOIN customers c ON c.customer_id = o.customer_id
                          LEFT JOIN users u ON u.user_id = o.created_by
                              WHERE " . implode(' AND ', $where) . $scope . " ORDER BY o.id DESC LIMIT $limit");
        $st->execute($args);
        return array_map(static function (array $r) {
            // A worker claim marker is not a reason to show anyone.
            if (strpos((string)$r['last_error'], 'claim:') === 0) $r['last_error'] = null;
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }
}
