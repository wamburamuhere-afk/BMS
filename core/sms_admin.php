<?php
declare(strict_types=1);
/**
 * core/sms_admin.php — platform SMS, super admin side (sms_plan.md phase 3).
 *
 * Read models for Platform Administration → SMS (overview, companies, history, messages) and the two
 * request flows (a company asks for more SMS or for its own sender name; the super admin approves or declines).
 * Every balance change still goes through core/sms_wallet.php: nothing here writes sms_ledger directly.
 * Message texts are never stored in the control database, so they can never be shown here; numbers are masked.
 */
require_once __DIR__ . '/sms_wallet.php';

if (!function_exists('smsAdminOverview')) {
    /** Platform figures for the Overview tab. Never throws on a NextSMS problem (balance is null then). */
    function smsAdminOverview(bool $liveBalance = false): array
    {
        $ctl = getControlPdo();
        $provider = smsPlatformConfigured() ? smsProviderBalanceCached(300, $liveBalance) : null;
        $stock = smsWalletFreeStock($provider);
        $m = $ctl->query("SELECT COALESCE(SUM(CASE WHEN status = 'sent' THEN COALESCE(parts, parts_held) END), 0) AS parts,
                                 COALESCE(SUM(CASE WHEN status = 'sent' THEN COALESCE(parts, parts_held) * price END), 0) AS sales,
                                 COALESCE(SUM(CASE WHEN status = 'sent' THEN cost END), 0) AS cost,
                                 SUM(status IN ('rejected','failed')) AS failed,
                                 SUM(status IN ('unknown','holding')) AS waiting
                            FROM sms_messages WHERE created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetch(PDO::FETCH_ASSOC);
        $given = $ctl->query("SELECT COALESCE(SUM(parts), 0) AS parts, COALESCE(SUM(amount), 0) AS amount FROM sms_ledger
                               WHERE tenant_id > 0 AND type IN ('credit','reversal') AND created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetch(PDO::FETCH_ASSOC);
        $acct = smsPlatformAccount();
        return [
            'configured'      => smsPlatformConfigured(),
            'mode'            => smsPlatformMode(),
            'token_blocked'   => smsPlatformTokenBlocked(),
            'fingerprint'     => smsPlatformConfigured() ? smsPlatformTokenFingerprint() : '',
            'config_file'     => smsPlatformConfigFile(),
            'provider_tzs'    => $provider,
            'stock'           => $stock,
            'reserve'         => smsWalletBalance(0),
            'reserve_used'    => smsWalletReserveUsedThisMonth(),
            'reserve_cap'     => (int)smsWalletSetting('sms_reserve_monthly_cap'),
            'companies_on'    => (int)$ctl->query('SELECT COUNT(*) FROM sms_accounts WHERE tenant_id > 0 AND enabled = 1')->fetchColumn(),
            'pending'         => (int)$ctl->query("SELECT COUNT(*) FROM sms_requests WHERE status = 'pending'")->fetchColumn(),
            'month_parts'     => (int)$m['parts'],
            'month_sales'     => (float)$m['sales'],
            'month_cost'      => (float)$m['cost'],
            'month_failed'    => (int)$m['failed'],
            'month_waiting'   => (int)$m['waiting'],
            'month_given'     => (int)$given['parts'],
            'month_given_tzs' => (float)$given['amount'],
            'low_balance_tzs' => (float)($acct['low_balance'] ?? 0),
            'allocations'     => smsAllocationHistory(20),
        ];
    }
}

if (!function_exists('smsAdminCompanies')) {
    /**
     * Every company (not deleted) with its SMS account, balance, use this month and pending requests.
     * Filters: q (name / subdomain), sms ('on' | 'off').
     */
    function smsAdminCompanies(array $f = []): array
    {
        $where = ["t.status <> 'deleted'"]; $args = [];
        $q = trim((string)($f['q'] ?? ''));
        if ($q !== '') { $where[] = '(t.company_name LIKE ? OR t.subdomain LIKE ?)'; $args[] = "%$q%"; $args[] = "%$q%"; }
        if (($f['sms'] ?? '') === 'on')  $where[] = 'COALESCE(a.enabled, 0) = 1';
        if (($f['sms'] ?? '') === 'off') $where[] = 'COALESCE(a.enabled, 0) = 0';
        $sql = "SELECT t.id, t.company_name, t.subdomain, t.status,
                       COALESCE(a.enabled, 0) AS enabled, a.sender_name, a.price, a.low_threshold, a.essential_fallback,
                       a.tenant_id IS NOT NULL AS has_account,
                       COALESCE((SELECT SUM(l.parts) FROM sms_ledger l WHERE l.tenant_id = t.id), 0) AS balance,
                       COALESCE((SELECT SUM(COALESCE(m.parts, m.parts_held)) FROM sms_messages m
                                  WHERE m.tenant_id = t.id AND m.status = 'sent' AND m.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')), 0) AS month_parts,
                       (SELECT COUNT(*) FROM sms_requests r WHERE r.tenant_id = t.id AND r.status = 'pending') AS pending
                  FROM tenants t
             LEFT JOIN sms_accounts a ON a.tenant_id = t.id
                 WHERE " . implode(' AND ', $where) . "
              ORDER BY COALESCE(a.enabled, 0) DESC, t.company_name
                 LIMIT 2000";
        $st = getControlPdo()->prepare($sql);
        $st->execute($args);
        $default = (float)smsWalletSetting('sms_default_price');
        $min = (float)smsWalletSetting('sms_cost_per_part') + (float)smsWalletSetting('sms_min_margin');
        return array_map(static function (array $r) use ($default, $min) {
            $r['id'] = (int)$r['id']; $r['enabled'] = (int)$r['enabled']; $r['balance'] = (int)$r['balance'];
            $r['month_parts'] = (int)$r['month_parts']; $r['pending'] = (int)$r['pending'];
            $r['price'] = $r['price'] === null ? $default : (float)$r['price'];
            $r['low_threshold'] = $r['low_threshold'] === null ? 100 : (int)$r['low_threshold'];
            $r['essential_fallback'] = (int)($r['essential_fallback'] ?? 0);
            $r['below_min'] = $r['price'] < $min;   // the minimum moved up after this price was set
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }
}

if (!function_exists('smsAdminCompanyLedger')) {
    /** A company's (or the reserve's, 0) ledger, newest first. Credits say whether they can still be reversed. */
    function smsAdminCompanyLedger(int $tenantId, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $st = getControlPdo()->prepare("SELECT l.id, l.type, l.parts, l.amount, l.reference, l.note, l.created_by, l.created_at, l.message_id,
                                               (SELECT COUNT(*) FROM sms_ledger r WHERE r.type = 'reversal' AND r.reference = CONCAT('reverses:', l.id)) AS reversed
                                          FROM sms_ledger l WHERE l.tenant_id = ? ORDER BY l.id DESC LIMIT $limit");
        $st->execute([$tenantId]);
        return array_map(static function (array $r) {
            $r['id'] = (int)$r['id']; $r['parts'] = (int)$r['parts']; $r['amount'] = (float)$r['amount'];
            $r['reversed'] = (int)$r['reversed'] > 0;
            $r['can_reverse'] = $r['type'] === 'credit' && !$r['reversed'];
            return $r;
        }, $st->fetchAll(PDO::FETCH_ASSOC));
    }
}

if (!function_exists('smsAdminMessages')) {
    /**
     * Messages across companies, newest first: masked number, sender, parts, price, status, reason. Never the text
     * (it is not stored here). Filters: tenant_id, status, kind, from, to (Y-m-d).
     */
    function smsAdminMessages(array $f = [], int $limit = 500): array
    {
        $where = ['1=1']; $args = [];
        if (!empty($f['tenant_id']) && ctype_digit((string)$f['tenant_id'])) { $where[] = 'm.tenant_id = ?'; $args[] = (int)$f['tenant_id']; }
        $statuses = ['holding', 'sent', 'rejected', 'failed', 'unknown', 'delivered', 'undelivered'];
        if (in_array($f['status'] ?? '', $statuses, true)) { $where[] = 'm.status = ?'; $args[] = $f['status']; }
        if (in_array($f['kind'] ?? '', ['essential', 'test', 'manual', 'notice', 'automatic'], true)) { $where[] = 'm.kind = ?'; $args[] = $f['kind']; }
        foreach (['from' => '>=', 'to' => '<'] as $k => $op) {
            $d = (string)($f[$k] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false) {
                $where[] = "m.created_at $op ?";
                $args[] = $k === 'to' ? date('Y-m-d', strtotime($d . ' +1 day')) : $d;
            }
        }
        $limit = max(1, min(2000, $limit));
        $st = getControlPdo()->prepare("SELECT m.id, m.tenant_id, m.paid_by, m.kind, m.event, m.recipient_masked, m.sender, m.mode,
                                               m.parts_held, m.parts, m.price, m.cost, m.status, m.reason, m.created_at, m.sent_at,
                                               m.delivered_at, t.company_name, t.subdomain
                                          FROM sms_messages m LEFT JOIN tenants t ON t.id = m.tenant_id
                                         WHERE " . implode(' AND ', $where) . " ORDER BY m.id DESC LIMIT $limit");
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

// ───────────────────────────────────────────────────────────── requests ──

if (!function_exists('smsRequestCreate')) {
    /**
     * A company asks for more SMS ('topup', quantity) or for its own sender name ('sender', name). One pending
     * request of each type at a time. Rings the super admin's bell.
     *
     * @return array{ok:bool, message:string, id:?int}
     */
    function smsRequestCreate(int $tenantId, string $type, ?int $quantity, ?string $value, string $note, ?int $byId, ?string $byName): array
    {
        $fail = static fn(string $m) => ['ok' => false, 'message' => $m, 'id' => null];
        if ($tenantId <= 0) return $fail('Not a company.');
        if (!in_array($type, ['topup', 'sender'], true)) return $fail('Unknown request.');
        $note = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $note) ?? '');
        if (mb_strlen($note) > 500) return $fail('The note is too long (500 characters at most).');
        if ($type === 'topup') {
            if ($quantity === null || $quantity < 1 || $quantity > 1000000) return $fail('How many SMS: a whole number from 1 to 1,000,000.');
            $value = null;
        } else {
            $value = smsWalletValidSenderName((string)$value);
            if ($value === '') return $fail('Sender name: 3 to 11 letters, digits or spaces, starting with a letter.');
            $quantity = null;
        }
        $ctl = getControlPdo();
        $t = $ctl->prepare("SELECT company_name, subdomain FROM tenants WHERE id = ? AND status <> 'deleted'");
        $t->execute([$tenantId]);
        $co = $t->fetch(PDO::FETCH_ASSOC);
        if (!$co) return $fail('Company not found.');
        $ctl->beginTransaction();
        try {
            // Serialise per company so two clicks cannot leave two pending requests.
            smsWalletEnsureAccount($tenantId);
            $ctl->prepare('SELECT tenant_id FROM sms_accounts WHERE tenant_id = ? FOR UPDATE')->execute([$tenantId]);
            $p = $ctl->prepare("SELECT id FROM sms_requests WHERE tenant_id = ? AND request_type = ? AND status = 'pending' LIMIT 1");
            $p->execute([$tenantId, $type]);
            if ($p->fetchColumn()) {
                $ctl->rollBack();
                return $fail($type === 'topup' ? 'A request for more SMS is already waiting for an answer.' : 'A sender name request is already waiting for an answer.');
            }
            $ctl->prepare('INSERT INTO sms_requests (tenant_id, request_type, quantity, requested_value, note, requested_by, requested_by_name)
                           VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$tenantId, $type, $quantity, $value, $note === '' ? null : $note, $byId,
                           $byName === null ? null : mb_substr($byName, 0, 191)]);
            $id = (int)$ctl->lastInsertId();
            $ctl->commit();
        } catch (Throwable $e) {
            if ($ctl->inTransaction()) $ctl->rollBack();
            return $fail('Could not record the request.');
        }
        try {
            $title = ($type === 'topup' ? "SMS request: $quantity SMS" : "Sender name request: $value") . ' — ' . $co['company_name'];
            $body = $co['company_name'] . ' (' . $co['subdomain'] . ') ' . ($type === 'topup' ? "asks for $quantity SMS." : "asks to send as \"$value\".")
                  . ($note !== '' ? ' Note: ' . $note : '');
            $ctl->prepare("INSERT INTO superadmin_notifications (type, title, body, tenant_id, tenant_name, subdomain) VALUES ('sms_request', ?, ?, ?, ?, ?)")
                ->execute([mb_substr($title, 0, 200), mb_substr($body, 0, 500), $tenantId, $co['company_name'], $co['subdomain']]);
        } catch (Throwable $e) {
            error_log('smsRequestCreate (bell): ' . $e->getMessage());
        }
        // And by e-mail, so a request is seen even when nobody is signed in to the superadmin panel.
        if (isset($title, $body)) smsPlatformAlertMail($title, $body . ' Answer it in Platform Administration → SMS → Requests.');
        return ['ok' => true, 'message' => 'Request sent. The provider will answer it.', 'id' => $id];
    }
}

if (!function_exists('smsRequestCancel')) {
    /** The company withdraws its own pending request. */
    function smsRequestCancel(int $tenantId, int $requestId): array
    {
        $st = getControlPdo()->prepare("UPDATE sms_requests SET status = 'cancelled', decided_at = NOW() WHERE id = ? AND tenant_id = ? AND status = 'pending'");
        $st->execute([$requestId, $tenantId]);
        return $st->rowCount() === 1 ? ['ok' => true, 'message' => 'Request withdrawn.'] : ['ok' => false, 'message' => 'That request is no longer waiting.'];
    }
}

if (!function_exists('smsRequestList')) {
    /** Requests, pending first then newest. Filters: status, tenant_id. */
    function smsRequestList(array $f = [], int $limit = 300): array
    {
        $where = ['1=1']; $args = [];
        if (in_array($f['status'] ?? '', ['pending', 'approved', 'declined', 'cancelled'], true)) { $where[] = 'r.status = ?'; $args[] = $f['status']; }
        if (!empty($f['tenant_id'])) { $where[] = 'r.tenant_id = ?'; $args[] = (int)$f['tenant_id']; }
        $limit = max(1, min(1000, $limit));
        $st = getControlPdo()->prepare("SELECT r.*, t.company_name, t.subdomain, s.name AS decided_by_name,
                                               COALESCE((SELECT SUM(l.parts) FROM sms_ledger l WHERE l.tenant_id = r.tenant_id), 0) AS balance
                                          FROM sms_requests r
                                     LEFT JOIN tenants t ON t.id = r.tenant_id
                                     LEFT JOIN superadmins s ON s.id = r.decided_by
                                         WHERE " . implode(' AND ', $where) . "
                                      ORDER BY r.status = 'pending' DESC, r.id DESC LIMIT $limit");
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('smsRequestDecidedNotice')) {
    /** "Your request was answered" SMS to the owner (declines and sender names; a given top-up says "SMS received"). */
    function smsRequestDecidedNotice(array $req, bool $approved, string $note): void
    {
        try {
            require_once __DIR__ . '/sms_notices.php';
            $sw = smsNoticeSetting('sms_notice_lang') !== 'en';
            $name = $req['request_type'] === 'sender'
                ? ($sw ? 'jina ' : 'sender name ') . (string)$req['requested_value']
                : ($sw ? 'SMS ' : '') . number_format((int)$req['quantity']) . ($sw ? '' : ' SMS');
            $result = $approved ? ($sw ? 'limekubaliwa' : 'approved') : ($sw ? 'limekataliwa' : 'declined');
            smsNoticeSend((int)$req['tenant_id'], 'request_decided', 'request=' . (int)$req['id'],
                          ['name' => $name, 'result' => $result, 'note' => mb_substr($note, 0, 80)]);
        } catch (Throwable $e) {
            error_log('smsRequestDecidedNotice: ' . $e->getMessage());
        }
    }
}

if (!function_exists('smsRequestDecide')) {
    /**
     * Approve or decline a pending request. Approving a top-up gives SMS through smsWalletGive (reference required,
     * or free with a note; parts may differ from what was asked); approving a sender name sets it on the account.
     * The request is claimed first (pending → decided in one UPDATE), so two super admins clicking at once cannot
     * both give; if the give is refused the request goes back to pending.
     *
     * $in: parts, reference, free (bool), note (decision note / free reason), price (optional),
     *      sender_name (optional: approve a sender request under the exact name NextSMS registered)
     * @return array{ok:bool, message:string}
     */
    function smsRequestDecide(int $requestId, bool $approve, array $in, int $superadminId, string $by): array
    {
        $ctl = getControlPdo();
        $st = $ctl->prepare('SELECT * FROM sms_requests WHERE id = ?');
        $st->execute([$requestId]);
        $req = $st->fetch(PDO::FETCH_ASSOC);
        if (!$req) return ['ok' => false, 'message' => 'Request not found.'];
        if ($req['status'] !== 'pending') return ['ok' => false, 'message' => 'That request was already answered.'];
        $note = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string)($in['note'] ?? '')) ?? '');
        if (mb_strlen($note) > 500) return ['ok' => false, 'message' => 'The note is too long (500 characters at most).'];
        $tid = (int)$req['tenant_id'];

        if (!$approve) {
            if ($note === '') return ['ok' => false, 'message' => 'Say why it is declined (the company will see it).'];
            $u = $ctl->prepare("UPDATE sms_requests SET status = 'declined', decided_by = ?, decided_at = NOW(), decision_note = ? WHERE id = ? AND status = 'pending'");
            $u->execute([$superadminId, $note, $requestId]);
            if ($u->rowCount() !== 1) return ['ok' => false, 'message' => 'That request was already answered.'];
            smsRequestDecidedNotice($req, false, $note);
            return ['ok' => true, 'message' => 'Request declined.'];
        }

        if ($req['request_type'] === 'sender') {
            // The super admin may correct the spelling to exactly what NextSMS registered (else NextSMS refuses it).
            $given = trim((string)($in['sender_name'] ?? ''));
            $name = smsWalletValidSenderName($given !== '' ? $given : (string)$req['requested_value']);
            if ($name === '') return ['ok' => false, 'message' => $given !== ''
                ? 'Sender name: 3 to 11 letters, digits or spaces, starting with a letter.'
                : 'The requested name is not a valid sender name; decline it instead.'];
            if ($name !== (string)$req['requested_value'] && $note === '') $note = "Approved as \"$name\" (the name NextSMS registered).";
            $u = $ctl->prepare("UPDATE sms_requests SET status = 'approved', decided_by = ?, decided_at = NOW(), decision_note = ? WHERE id = ? AND status = 'pending'");
            $u->execute([$superadminId, $note === '' ? null : $note, $requestId]);
            if ($u->rowCount() !== 1) return ['ok' => false, 'message' => 'That request was already answered.'];
            $r = smsWalletUpdateAccount($tid, ['sender_name' => $name]);
            if (!$r['ok']) {
                $ctl->prepare("UPDATE sms_requests SET status = 'pending', decided_by = NULL, decided_at = NULL, decision_note = NULL WHERE id = ?")->execute([$requestId]);
                return $r;
            }
            smsRequestDecidedNotice(array_merge($req, ['requested_value' => $name]), true, $note);
            return ['ok' => true, 'message' => "Sender name \"$name\" set. Make sure NextSMS has approved it, otherwise its messages will be refused."];
        }

        // top-up
        $parts = (string)($in['parts'] ?? '');
        $parts = $parts === '' ? (int)$req['quantity'] : (ctype_digit($parts) ? (int)$parts : 0);
        $free = !empty($in['free']);
        $reference = trim((string)($in['reference'] ?? ''));
        $price = isset($in['price']) && $in['price'] !== '' ? (is_numeric($in['price']) ? (float)$in['price'] : -1.0) : null;
        if ($price !== null && $price < 0) return ['ok' => false, 'message' => 'Price must be a number.'];
        // Light checks before claiming, so an obvious mistake does not flip the request at all.
        if ($parts < 1 || $parts > 1000000) return ['ok' => false, 'message' => 'SMS to give: a whole number from 1 to 1,000,000.'];
        if (!$free && $reference === '') return ['ok' => false, 'message' => 'A payment reference is required (or mark it free, with a note).'];
        if ($free && $note === '') return ['ok' => false, 'message' => 'A free gift needs a note saying why.'];

        $u = $ctl->prepare("UPDATE sms_requests SET status = 'approved', decided_by = ?, decided_at = NOW(), decision_note = ? WHERE id = ? AND status = 'pending'");
        $u->execute([$superadminId, $note === '' ? null : $note, $requestId]);
        if ($u->rowCount() !== 1) return ['ok' => false, 'message' => 'That request was already answered.'];
        $g = smsWalletGive($tid, $parts, $reference, $note === '' ? "request #$requestId" : $note, $by, $price, $free);
        if (!$g['ok']) {
            $ctl->prepare("UPDATE sms_requests SET status = 'pending', decided_by = NULL, decided_at = NULL, decision_note = NULL WHERE id = ? AND ledger_id IS NULL")
                ->execute([$requestId]);
            return ['ok' => false, 'message' => $g['message']];
        }
        $ctl->prepare('UPDATE sms_requests SET ledger_id = ? WHERE id = ?')->execute([$g['ledger_id'], $requestId]);
        return ['ok' => true, 'message' => $g['message']];
    }
}

// ───────────────────────────────────────────────────────────── settings ──

if (!function_exists('smsAdminSaveSettings')) {
    /**
     * Save the platform SMS settings (only the keys given). All validated first; nothing is saved if one is wrong.
     * @return array{ok:bool, message:string, below_min?:int}
     */
    function smsAdminSaveSettings(array $in): array
    {
        $rules = [
            'sms_cost_per_part'          => ['float', 0.01, 1000, 'NextSMS cost per SMS'],
            'sms_min_margin'             => ['float', 0, 1000, 'Minimum margin'],
            'sms_default_price'          => ['float', 0.01, 1000, 'Default price'],
            'sms_company_daily_ceiling'  => ['int', 1, 1000000, 'Daily limit per company'],
            'sms_reserve_monthly_cap'    => ['int', 0, 10000000, 'Reserve monthly limit'],
            'sms_essential_fallback_cap' => ['int', 0, 10000, 'Reserve-paid codes per company per day'],
            'sms_reconcile_tolerance'    => ['float', 0, 1000000, 'Reconciliation tolerance'],
        ];
        $new = [];
        foreach ($rules as $k => [$type, $min, $max, $label]) {
            if (!array_key_exists($k, $in)) continue;
            $raw = trim((string)$in[$k]);
            $okNum = $type === 'int' ? ctype_digit($raw) : (is_numeric($raw) && preg_match('/^\d+(\.\d{1,2})?$/', $raw));
            if (!$okNum || (float)$raw < $min || (float)$raw > $max) {
                return ['ok' => false, 'message' => sprintf('%s: a %s from %s to %s.', $label, $type === 'int' ? 'whole number' : 'number', number_format((float)$min, $type === 'int' ? 0 : 2), number_format((float)$max))];
            }
            $new[$k] = $type === 'int' ? (string)(int)$raw : (string)round((float)$raw, 2);
        }
        if (!$new) return ['ok' => true, 'message' => 'Nothing to change.'];
        $eff = static fn(string $k) => (float)($new[$k] ?? smsWalletSetting($k));
        $floor = $eff('sms_cost_per_part') + $eff('sms_min_margin');
        if ($eff('sms_default_price') < $floor) {
            return ['ok' => false, 'message' => sprintf('Default price must be at least TZS %.2f (cost plus the minimum margin).', $floor)];
        }
        foreach ($new as $k => $v) smsWalletSettingSet($k, $v);
        $below = (int)getControlPdo()->query('SELECT COUNT(*) FROM sms_accounts WHERE tenant_id > 0 AND price < ' . number_format($floor, 2, '.', ''))->fetchColumn();
        return ['ok' => true, 'message' => 'SMS settings saved.' . ($below > 0 ? " $below company price(s) are now below the minimum: their gives are refused until you raise them." : ''), 'below_min' => $below];
    }
}
