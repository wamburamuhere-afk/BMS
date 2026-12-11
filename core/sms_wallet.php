<?php
/**
 * core/sms_wallet.php — the platform SMS wallet for BMS companies (sms_plan.md phase 2).
 * ------------------------------------------------------------------------------------
 * Every SMS a company sends is paid here, from its prepaid SMS in the control database. core/sms.php hands each
 * recorded message (sms_outbox row) to smsWalletSendOutboxRow(). Companies never see a token (A1).
 *
 * MONEY RULES (A2-A6, A10-A12, A17):
 *   - Nothing goes until allowed: the super admin's switch (sms_accounts.enabled) is OFF by default and is the only
 *     company switch (B7); automatic messages also need their event switched on by the company
 *     (system_settings sms_event_<event> = 1); the reserve fallback is off per company.
 *   - The balance is the sum of an append-only ledger in the control database: a company sees it, never changes it,
 *     and restoring an old company backup cannot give used SMS back.
 *   - HOLD, CHARGE, RELEASE. Parts are held under a row lock (SELECT … FOR UPDATE) before NextSMS is called, so two
 *     sends at once can never spend the same SMS. On NextSMS's answer the accepted message is charged with NextSMS's
 *     own smsCount and the hold released; a refused one releases it.
 *   - NEVER TWICE. One sms_messages row per company message (its outbox id): a retry of a sent message answers
 *     "already sent"; one whose outcome is unknown (no answer) is not resent — its hold stays until the outcome is
 *     known (core/sms_delivery.php), because resending could charge twice.
 *   - NO LOSS: no balance below zero (company, reserve), no price below cost + margin, nothing given beyond free
 *     stock, a monthly cap on the reserve, a per-company daily ceiling, and a known NextSMS balance that cannot cover
 *     a message stops it.
 *   - THE BMS ALLOCATION: the NextSMS account is shared (other systems, resale), so BMS never treats all of it as
 *     its own. The super admin allocates SMS to BMS (sms_allocations), never more than NextSMS holds; companies and
 *     the reserve are given only from what is free in that allocation (smsWalletFreeStock).
 *
 * Sender (A7): the company's approved sender name; until it has one, BJP TECH with "<Company>: " at the start of
 * the message — part of the text, so counted in the parts and charged.
 */

declare(strict_types=1);

require_once __DIR__ . '/sms_platform.php';
require_once __DIR__ . '/sms.php';

// ─────────────────────────────────────────────────────────────── settings ──

if (!function_exists('smsWalletSettingDefaults')) {
    /** Platform settings (control platform_settings) the wallet reads, with their defaults. */
    function smsWalletSettingDefaults(): array
    {
        return [
            'sms_cost_per_part'          => '11',    // TZS NextSMS charges per part
            'sms_min_margin'             => '2',     // TZS: a company price below cost + this is refused
            'sms_default_price'          => '15',    // TZS per part for a new company (A8)
            'sms_company_daily_ceiling'  => '2000',  // parts per company per day; above it the company pauses
            'sms_reserve_monthly_cap'    => '0',     // parts the reserve may pay per month; 0 = nothing (A5)
            'sms_essential_fallback_cap' => '20',    // reserve-paid essential messages per company per day
            'sms_reconcile_tolerance'    => '0',     // TZS NextSMS may charge LESS than BMS recorded in a day before an alert
        ];
    }
}

if (!function_exists('smsWalletSetting')) {
    function smsWalletSetting(string $key): string
    {
        $def = smsWalletSettingDefaults()[$key] ?? '';
        $v = smsPlatformSettingGet($key);
        return ($v === null || trim($v) === '') ? $def : trim($v);
    }
}

if (!function_exists('smsWalletSettingSet')) {
    function smsWalletSettingSet(string $key, string $value): void
    {
        smsPlatformSettingPut($key, $value);
    }
}

// ─────────────────────────────────────────────────────────────── accounts ──

if (!function_exists('smsWalletAccount')) {
    /** A company's SMS account (tenant 0 = the reserve). No row = off, default price. */
    function smsWalletAccount(int $tenantId): array
    {
        $st = getControlPdo()->prepare('SELECT * FROM sms_accounts WHERE tenant_id = ?');
        $st->execute([$tenantId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row + ['exists' => true];
        return ['tenant_id' => $tenantId, 'enabled' => 0, 'sender_name' => null,
                'price' => (float)smsWalletSetting('sms_default_price'), 'low_threshold' => 100,
                'essential_fallback' => 0, 'exists' => false];
    }
}

if (!function_exists('smsWalletEnsureAccount')) {
    /** Create the account row if missing (off, default price). Never changes an existing row. */
    function smsWalletEnsureAccount(int $tenantId): void
    {
        getControlPdo()->prepare('INSERT IGNORE INTO sms_accounts (tenant_id, price) VALUES (?, ?)')
            ->execute([$tenantId, (float)smsWalletSetting('sms_default_price')]);
    }
}

if (!function_exists('smsWalletBalance')) {
    /** SMS parts available to a company (or the reserve, 0): the sum of its ledger. */
    function smsWalletBalance(int $tenantId): int
    {
        $st = getControlPdo()->prepare('SELECT COALESCE(SUM(parts), 0) FROM sms_ledger WHERE tenant_id = ?');
        $st->execute([$tenantId]);
        return (int)$st->fetchColumn();
    }
}

if (!function_exists('smsWalletLedgerAdd')) {
    /** Append one ledger line. The ONLY way the ledger is written: nothing is ever updated or deleted. */
    function smsWalletLedgerAdd(int $tenantId, string $type, int $parts, float $amount = 0.0, ?int $messageId = null,
                                ?string $reference = null, ?string $note = null, ?string $by = null): int
    {
        $ctl = getControlPdo();
        $ctl->prepare('INSERT INTO sms_ledger (tenant_id, type, parts, amount, message_id, reference, note, created_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$tenantId, $type, $parts, round($amount, 2), $messageId,
                       $reference === null ? null : mb_substr($reference, 0, 100),
                       $note === null ? null : mb_substr($note, 0, 300),
                       $by === null ? null : mb_substr($by, 0, 191)]);
        return (int)$ctl->lastInsertId();
    }
}

if (!function_exists('smsWalletSetEnabled')) {
    /** The super admin's switch for one company. */
    function smsWalletSetEnabled(int $tenantId, bool $on): void
    {
        if ($tenantId <= 0) return;
        smsWalletEnsureAccount($tenantId);
        getControlPdo()->prepare('UPDATE sms_accounts SET enabled = ? WHERE tenant_id = ?')->execute([$on ? 1 : 0, $tenantId]);
    }
}

if (!function_exists('smsWalletValidSenderName')) {
    /** A NextSMS sender name: 3-11 letters, digits or spaces, starting with a letter. Returns the cleaned name or ''. */
    function smsWalletValidSenderName(string $name): string
    {
        $name = trim((string)preg_replace('/\s+/', ' ', $name));
        return preg_match('/^[A-Za-z][A-Za-z0-9 ]{2,10}$/', $name) ? $name : '';
    }
}

if (!function_exists('smsWalletUpdateAccount')) {
    /**
     * The super admin's settings for one company: sender name ('' = none: BJP TECH + company prefix), price,
     * low threshold, essential fallback. Refuses a price below cost + margin.
     *
     * @return array{ok:bool, message:string}
     */
    function smsWalletUpdateAccount(int $tenantId, array $in): array
    {
        if ($tenantId <= 0) return ['ok' => false, 'message' => 'Not a company.'];
        smsWalletEnsureAccount($tenantId);
        $sets = []; $args = [];
        if (array_key_exists('sender_name', $in)) {
            $raw = trim((string)$in['sender_name']);
            $clean = $raw === '' ? '' : smsWalletValidSenderName($raw);
            if ($raw !== '' && $clean === '') return ['ok' => false, 'message' => 'Sender name: 3 to 11 letters, digits or spaces, starting with a letter.'];
            $sets[] = 'sender_name = ?'; $args[] = $clean === '' ? null : $clean;
        }
        if (array_key_exists('price', $in)) {
            $price = round((float)$in['price'], 2);
            $min = (float)smsWalletSetting('sms_cost_per_part') + (float)smsWalletSetting('sms_min_margin');
            if (!is_numeric($in['price']) || $price < $min) return ['ok' => false, 'message' => sprintf('Price must be at least TZS %.2f (cost plus the minimum margin).', $min)];
            if ($price > 1000) return ['ok' => false, 'message' => 'Price is too high (more than TZS 1,000 per SMS).'];
            $sets[] = 'price = ?'; $args[] = $price;
        }
        if (array_key_exists('low_threshold', $in)) {
            $lt = (int)$in['low_threshold'];
            if ($lt < 0 || $lt > 1000000) return ['ok' => false, 'message' => 'Low level: 0 to 1,000,000 SMS.'];
            $sets[] = 'low_threshold = ?'; $args[] = $lt;
        }
        if (array_key_exists('essential_fallback', $in)) { $sets[] = 'essential_fallback = ?'; $args[] = empty($in['essential_fallback']) ? 0 : 1; }
        if (!$sets) return ['ok' => true, 'message' => 'Nothing to change.'];
        $args[] = $tenantId;
        getControlPdo()->prepare('UPDATE sms_accounts SET ' . implode(', ', $sets) . ' WHERE tenant_id = ?')->execute($args);
        return ['ok' => true, 'message' => 'Saved.'];
    }
}

// ───────────────────────────────────────────────────────────── stock & giving ──

if (!function_exists('smsProviderBalanceCached')) {
    /** NextSMS's balance in TZS, read at most every $maxAge seconds (kept in platform_settings). Null = unreadable. */
    function smsProviderBalanceCached(int $maxAge = 300, bool $forceLive = false): ?float
    {
        if (!$forceLive) {
            try {
                $st = getControlPdo()->prepare("SELECT setting_value, TIMESTAMPDIFF(SECOND, updated_at, NOW()) AS age
                                                  FROM platform_settings WHERE setting_key = 'sms_provider_balance'");
                $st->execute();
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row && $row['age'] !== null && (int)$row['age'] <= $maxAge && is_numeric($row['setting_value'])) {
                    return (float)$row['setting_value'];
                }
            } catch (Throwable $e) { /* fall through to a live read */ }
        }
        $b = smsPlatformBalance();
        if ($b['error'] !== null || $b['amount'] === null) return null;
        try {
            // updated_at only moves when the value changes; touch it so the cache age is right.
            getControlPdo()->prepare("INSERT INTO platform_settings (setting_key, setting_value) VALUES ('sms_provider_balance', ?)
                                      ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()")
                ->execute([(string)$b['amount']]);
        } catch (Throwable $e) {}
        return $b['amount'];
    }
}

if (!function_exists('smsAllocationTotals')) {
    /**
     * [allocated, given, used] in SMS parts, all time. allocated = SUM(sms_allocations.parts); given = SMS given to
     * companies and the reserve, net of reversals (credit + reversal + adjustment lines); used = SMS charged on sends.
     * A missing sms_allocations table (control database not set up yet) counts as nothing allocated.
     */
    function smsAllocationTotals(): array
    {
        $ctl = getControlPdo();
        try { $allocated = (int)$ctl->query('SELECT COALESCE(SUM(parts), 0) FROM sms_allocations')->fetchColumn(); }
        catch (Throwable $e) { $allocated = 0; }
        $r = $ctl->query("SELECT COALESCE(SUM(CASE WHEN type IN ('credit','reversal','adjustment') THEN parts END), 0) AS given,
                                 COALESCE(-SUM(CASE WHEN type = 'charge' THEN parts END), 0) AS used,
                                 COALESCE(-SUM(CASE WHEN type IN ('hold','release') THEN parts END), 0) AS held
                            FROM sms_ledger")->fetch(PDO::FETCH_ASSOC);
        return ['allocated' => $allocated, 'given' => (int)$r['given'], 'used' => (int)$r['used'], 'held' => max(0, (int)$r['held'])];
    }
}

if (!function_exists('smsWalletFreeStock')) {
    /**
     * The BMS allocation and what is left of it.
     *   provider_parts  SMS the whole NextSMS account holds (balance / cost); null when it cannot be read
     *   allocated       SMS allocated to BMS, all time (allocations − returns)
     *   used            SMS BMS has sent (charged), all time
     *   bms_remaining   allocated − used: BMS's SMS not yet sent, which NextSMS must cover
     *   companies       given to companies, not yet used        reserve  in the platform reserve
     *   holding         held for messages waiting for NextSMS's answer
     *   free            allocated − given: what can still be given to companies or the reserve
     *   outside         provider_parts − bms_remaining: NextSMS SMS not allocated to BMS (other systems, resale)
     *   short           SMS NextSMS is missing to cover BMS's remaining allocation (0 when covered)
     *
     * @return array{free:int, provider_parts:?int, allocated:int, given:int, used:int, bms_remaining:int, companies:int,
     *               reserve:int, holding:int, outside:?int, short:int, covered:?bool}
     */
    function smsWalletFreeStock(?float $providerBalance = null): array
    {
        $providerBalance = $providerBalance ?? smsProviderBalanceCached(60);
        $cost = max(0.01, (float)smsWalletSetting('sms_cost_per_part'));
        $companies = (int)getControlPdo()->query(
            'SELECT COALESCE(SUM(b), 0) FROM (SELECT GREATEST(SUM(parts), 0) AS b FROM sms_ledger WHERE tenant_id > 0 GROUP BY tenant_id) x'
        )->fetchColumn();
        $reserve = max(0, smsWalletBalance(0));
        $t = smsAllocationTotals();
        $remaining = $t['allocated'] - $t['used'];
        $provParts = $providerBalance === null ? null : (int)floor($providerBalance / $cost);
        $outside = $provParts === null ? null : $provParts - max(0, $remaining);
        return ['free' => $t['allocated'] - $t['given'], 'provider_parts' => $provParts,
                'allocated' => $t['allocated'], 'given' => $t['given'], 'used' => $t['used'], 'bms_remaining' => $remaining,
                'companies' => $companies, 'reserve' => $reserve, 'holding' => $t['held'],
                'outside' => $outside, 'short' => $outside !== null && $outside < 0 ? -$outside : 0,
                'covered' => $outside === null ? null : $outside >= 0];
    }
}

if (!function_exists('smsAllocationRecord')) {
    /**
     * Allocate SMS from NextSMS to BMS ('allocate') or give unused ones back ('return'). Append-only.
     *   allocate: refused when NextSMS's balance cannot be read, or when BMS would then hold more than NextSMS has
     *             (bms_remaining + parts > provider_parts).
     *   return:   only SMS that are free (not given to a company or the reserve).
     * The NextSMS balance read at that moment is stored with the line.
     *
     * @return array{ok:bool, message:string, id:?int}
     */
    function smsAllocationRecord(string $type, int $parts, string $reference, string $note, string $by, ?float $providerBalance = null): array
    {
        $fail = static fn(string $m) => ['ok' => false, 'message' => $m, 'id' => null];
        if (!in_array($type, ['allocate', 'return'], true)) return $fail('Choose allocate or return.');
        if ($parts < 1 || $parts > 10000000) return $fail('SMS: a whole number from 1 to 10,000,000.');
        $reference = trim($reference); $note = trim($note);
        if (preg_match('/[\x00-\x1F\x7F]/', $reference . $note)) return $fail('Reference and note must be on one line.');
        if ($type === 'return' && $note === '') return $fail('Say why the SMS are returned (note).');

        // Always a fresh NextSMS balance for an allocation: it is the limit. Read before the lock (network call).
        $providerBalance = $providerBalance ?? smsProviderBalanceCached(0, $type === 'allocate');
        if ($type === 'allocate' && $providerBalance === null) {
            return $fail('The NextSMS balance cannot be read right now, so nothing can be allocated (it must be covered).');
        }
        $ctl = getControlPdo();
        smsWalletEnsureAccount(0);
        $ctl->beginTransaction();
        try {
            // The same lock as every give: an allocation and a give can never both pass on stale figures.
            $ctl->query('SELECT tenant_id FROM sms_accounts WHERE tenant_id = 0 FOR UPDATE')->fetchAll();
            $s = smsWalletFreeStock($providerBalance);
            if ($type === 'allocate') {
                $room = (int)$s['provider_parts'] - max(0, $s['bms_remaining']);
                if ($parts > $room) {
                    $ctl->rollBack();
                    return $fail('NextSMS holds ' . number_format((int)$s['provider_parts']) . ' SMS and BMS already has '
                               . number_format(max(0, $s['bms_remaining'])) . ' of them, so at most ' . number_format(max(0, $room))
                               . ' more can be allocated. Top up NextSMS first.');
                }
            } elseif ($parts > $s['free']) {
                $ctl->rollBack();
                return $fail('Only ' . number_format(max(0, $s['free'])) . ' SMS are free in the BMS allocation; the rest are with companies or the reserve.');
            }
            $ctl->prepare('INSERT INTO sms_allocations (type, parts, provider_tzs, provider_parts, reference, note, created_by)
                           VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$type, $type === 'allocate' ? $parts : -$parts,
                           $providerBalance === null ? null : round($providerBalance, 2), $s['provider_parts'],
                           $reference === '' ? null : mb_substr($reference, 0, 100), $note === '' ? null : mb_substr($note, 0, 300),
                           mb_substr($by, 0, 191)]);
            $id = (int)$ctl->lastInsertId();
            $ctl->commit();
            return ['ok' => true, 'id' => $id, 'message' => $type === 'allocate'
                ? 'Allocated ' . number_format($parts) . ' SMS to BMS.'
                : 'Returned ' . number_format($parts) . ' SMS to NextSMS.'];
        } catch (Throwable $e) {
            if ($ctl->inTransaction()) $ctl->rollBack();
            return $fail('Could not record it: ' . $e->getMessage());
        }
    }
}

if (!function_exists('smsAllocationHistory')) {
    /** The latest allocation lines, newest first. Empty when the table does not exist yet. */
    function smsAllocationHistory(int $limit = 50): array
    {
        try {
            return getControlPdo()->query('SELECT * FROM sms_allocations ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)))->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('smsWalletGive')) {
    /**
     * Give SMS to a company (tenant > 0) or fund the reserve (tenant 0). Against payment with a reference (A8); free
     * only with a note. Refused when the price is below cost + margin, the parts exceed free stock, or the same
     * reference was already given to this company (a paid invoice gives once).
     *
     * @return array{ok:bool, message:string, ledger_id:?int, duplicate?:bool}
     */
    function smsWalletGive(int $tenantId, int $parts, string $reference, string $note, string $by,
                           ?float $price = null, bool $free = false, ?float $providerBalance = null): array
    {
        $fail = static fn(string $m) => ['ok' => false, 'message' => $m, 'ledger_id' => null];
        if ($parts < 1 || $parts > 1000000) return $fail('SMS to give: a whole number from 1 to 1,000,000.');
        $reference = trim($reference); $note = trim($note);
        if (!$free && $reference === '') return $fail('A payment reference is required (or mark it free, with a note).');
        if ($free && $note === '') return $fail('A free gift needs a note saying why.');
        if (preg_match('/[\x00-\x1F\x7F]/', $reference . $note)) return $fail('Reference and note must be on one line.');

        $cost   = (float)smsWalletSetting('sms_cost_per_part');
        $margin = (float)smsWalletSetting('sms_min_margin');
        if ($tenantId > 0) {
            smsWalletEnsureAccount($tenantId);
            $acct  = smsWalletAccount($tenantId);
            $price = $price ?? (float)$acct['price'];
            if (!$free && $price < $cost + $margin) {
                return $fail(sprintf('Price TZS %.2f is below cost (%.2f) plus the minimum margin (%.2f).', $price, $cost, $margin));
            }
        } else {
            smsWalletEnsureAccount(0);
            $price = $cost;   // the reserve is valued at cost: it is our own expense
        }

        // NextSMS's balance is read before the lock: it may be a network call.
        $providerBalance = $providerBalance ?? smsProviderBalanceCached(60);
        $ctl = getControlPdo();
        $ctl->beginTransaction();
        try {
            // Serialise every give: two at once must not both pass the stock check.
            $ctl->query('SELECT tenant_id FROM sms_accounts WHERE tenant_id = 0 FOR UPDATE')->fetchAll();
            if ($reference !== '') {
                $dup = $ctl->prepare("SELECT id FROM sms_ledger WHERE tenant_id = ? AND type = 'credit' AND reference = ? LIMIT 1");
                $dup->execute([$tenantId, $reference]);
                if ($dupId = $dup->fetchColumn()) {
                    $ctl->rollBack();
                    return ['ok' => false, 'message' => "SMS were already given against reference $reference.", 'ledger_id' => (int)$dupId, 'duplicate' => true];
                }
            }
            $stock = smsWalletFreeStock($providerBalance);
            if ($stock['provider_parts'] === null) {
                $ctl->rollBack();
                return $fail('The NextSMS balance cannot be read right now, so nothing can be given (it would not be covered).');
            }
            if ($stock['short'] > 0) {
                $ctl->rollBack();
                return $fail('NextSMS holds ' . number_format((int)$stock['provider_parts']) . ' SMS, ' . number_format($stock['short'])
                           . ' fewer than BMS still has. Nothing more can be given until NextSMS is topped up.');
            }
            if ($parts > $stock['free']) {
                $ctl->rollBack();
                return $fail('Only ' . number_format(max(0, $stock['free'])) . ' SMS are free to give in the BMS allocation ('
                           . number_format($stock['allocated']) . ' allocated, ' . number_format($stock['given']) . ' already given). '
                           . 'Allocate more SMS to BMS first.');
            }
            $id = smsWalletLedgerAdd($tenantId, 'credit', $parts, $free ? 0.0 : $parts * $price, null,
                                     $reference !== '' ? $reference : null, ($free ? '[free] ' : '') . $note, $by);
            $ctl->commit();
            if ($tenantId > 0 && is_file(__DIR__ . '/sms_notices.php')) {   // "SMS received" to the owner, when switched on (phase 7)
                require_once __DIR__ . '/sms_notices.php';
                if (function_exists('smsNoticeSend')) {
                    smsNoticeSend($tenantId, 'sms_received', 'credit=' . $id, ['parts' => number_format($parts), 'balance' => number_format(smsWalletBalance($tenantId))]);
                }
            }
            return ['ok' => true, 'message' => "Gave $parts SMS" . ($free ? ' (free)' : sprintf(' at TZS %.2f', $price)) . '.', 'ledger_id' => $id];
        } catch (Throwable $e) {
            if ($ctl->inTransaction()) $ctl->rollBack();
            return $fail('Could not record it: ' . $e->getMessage());
        }
    }
}

if (!function_exists('smsWalletReverse')) {
    /**
     * Reverse a credit (a mistaken or refunded give) with a reason: a new 'reversal' line, never an edit. Refused when
     * it would take the balance below zero (those SMS were already used) or the credit was reversed before.
     *
     * @return array{ok:bool, message:string}
     */
    function smsWalletReverse(int $ledgerId, string $reason, string $by): array
    {
        $reason = trim($reason);
        if ($reason === '') return ['ok' => false, 'message' => 'A reversal needs a reason.'];
        $ctl = getControlPdo();
        $ctl->beginTransaction();
        try {
            $st = $ctl->prepare("SELECT * FROM sms_ledger WHERE id = ? AND type = 'credit'");
            $st->execute([$ledgerId]);
            $credit = $st->fetch(PDO::FETCH_ASSOC);
            if (!$credit) { $ctl->rollBack(); return ['ok' => false, 'message' => 'That is not a credit line.']; }
            $tid = (int)$credit['tenant_id'];
            smsWalletEnsureAccount($tid);
            $ctl->prepare('SELECT tenant_id FROM sms_accounts WHERE tenant_id = ? FOR UPDATE')->execute([$tid]);
            $dup = $ctl->prepare("SELECT COUNT(*) FROM sms_ledger WHERE type = 'reversal' AND reference = ?");
            $dup->execute(['reverses:' . $ledgerId]);
            if ((int)$dup->fetchColumn() > 0) { $ctl->rollBack(); return ['ok' => false, 'message' => 'That credit was already reversed.']; }
            $parts = (int)$credit['parts'];
            if (smsWalletBalance($tid) < $parts) {
                $ctl->rollBack();
                return ['ok' => false, 'message' => 'Cannot reverse: some of those SMS were already used (the balance would go below zero).'];
            }
            smsWalletLedgerAdd($tid, 'reversal', -$parts, -(float)$credit['amount'], null, 'reverses:' . $ledgerId, $reason, $by);
            $ctl->commit();
            return ['ok' => true, 'message' => "Reversed $parts SMS."];
        } catch (Throwable $e) {
            if ($ctl->inTransaction()) $ctl->rollBack();
            return ['ok' => false, 'message' => 'Could not record it: ' . $e->getMessage()];
        }
    }
}

if (!function_exists('smsWalletRecordProviderTopup')) {
    /** What BJP paid NextSMS (TZS, receipt): the one manual figure in the profit report. Reserve row, 0 parts. */
    function smsWalletRecordProviderTopup(float $amountTzs, string $reference, string $note, string $by): array
    {
        if ($amountTzs <= 0 || $amountTzs > 1000000000) return ['ok' => false, 'message' => 'Amount: more than 0.'];
        if (trim($reference) === '') return ['ok' => false, 'message' => 'The NextSMS receipt or reference is required.'];
        smsWalletEnsureAccount(0);
        smsWalletLedgerAdd(0, 'provider_topup', 0, $amountTzs, null, trim($reference), trim($note), $by);
        return ['ok' => true, 'message' => 'NextSMS top-up recorded.'];
    }
}

// ───────────────────────────────────────────────────────────── classification ──

if (!function_exists('smsKindFor')) {
    /**
     * [kind, event] for a message's context_type.
     *   essential — login code / password the person asked for (may fall back to the reserve, if switched on)
     *   test      — a test send from settings
     *   manual    — written or sent by staff on purpose (single SMS, sale receipt, bulk)
     *   notice    — platform notice (platform_notice:<event>), paid by the reserve
     *   automatic — everything else, with the context as its event: a new kind of message is OFF until its event
     *               is switched on (A5). Staff alerts are 'notif:<event_key>' (core/notify.php's SMS channel).
     */
    function smsKindFor(?string $contextType): array
    {
        $c = strtolower(trim((string)$contextType));
        if (in_array($c, ['login_code', 'portal_password', 'staff_otp'], true)) return ['essential', $c];
        if ($c === 'test') return ['test', 'test'];
        if (in_array($c, ['manual', 'single_sms', 'sale_receipt', 'bulk_sms', 'reminder'], true)) return ['manual', $c];
        if ($c === 'platform_notice' || strpos($c, 'platform_notice:') === 0) return ['notice', $c];
        return ['automatic', $c !== '' ? $c : 'other'];
    }
}

if (!function_exists('smsEventEnabled')) {
    /**
     * Is the company's automatic message $event switched on? Read fresh from system_settings (never the request
     * cache). Staff alerts ('notif:<event_key>') need the company's one switch sms_event_staff_alerts; the
     * notification rules then decide who gets them. Off by default.
     */
    function smsEventEnabled(string $event): bool
    {
        global $pdo;
        if (!($pdo instanceof PDO)) return false;
        $key = strpos($event, 'notif:') === 0 ? 'staff_alerts' : preg_replace('/[^a-z0-9_]/', '', strtolower($event));
        try {
            $st = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1');
            $st->execute(['sms_event_' . $key]);
            return trim((string)$st->fetchColumn()) === '1';
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('smsMaskNumber')) {
    /** 255712345678 → 2557******78: enough to tell messages apart, not to call anyone. */
    function smsMaskNumber(string $msisdn): string
    {
        $d = (string)preg_replace('/\D/', '', $msisdn);
        if (strlen($d) <= 6) return str_repeat('*', strlen($d));
        return substr($d, 0, 4) . str_repeat('*', strlen($d) - 6) . substr($d, -2);
    }
}

if (!function_exists('smsWalletCompanyName')) {
    function smsWalletCompanyName(int $tenantId): string
    {
        $st = getControlPdo()->prepare('SELECT company_name FROM tenants WHERE id = ?');
        $st->execute([$tenantId]);
        return trim((string)$st->fetchColumn());
    }
}

if (!function_exists('smsWalletSender')) {
    /**
     * [sender, text as sent] (A7): the company's approved sender name, or BJP TECH with "<Company>: " in front.
     * Platform notices go as BJP TECH without a prefix.
     */
    function smsWalletSender(int $tenantId, string $kind, string $body): array
    {
        if ($kind === 'notice' || $tenantId === 0) return [BMS_SMS_DEFAULT_SENDER, $body];
        $name = trim((string)(smsWalletAccount($tenantId)['sender_name'] ?? ''));
        if ($name !== '') return [$name, $body];
        $company = smsWalletCompanyName($tenantId);
        $prefix = $company !== '' ? $company . ': ' : '';
        return [BMS_SMS_DEFAULT_SENDER, ($prefix !== '' && strpos($body, $prefix) === 0 ? '' : $prefix) . $body];
    }
}

if (!function_exists('smsWalletTextAsSent')) {
    /** The exact text a company message goes out as (prefix included) — for previews and part counts. */
    function smsWalletTextAsSent(int $tenantId, string $body, string $contextType = 'manual'): string
    {
        [$kind] = smsKindFor($contextType);
        return smsWalletSender($tenantId, $kind, $body)[1];
    }
}

// ────────────────────────────────────────────────────────────────── sending ──

if (!function_exists('smsWalletRefusalBeforeHold')) {
    /** Why a company may not send this kind of message at all (setup and switches, not money), or null. */
    function smsWalletRefusalBeforeHold(int $tenantId, string $kind, string $event): ?string
    {
        if ($why = smsPlatformRefusal()) return $why;
        if ($tenantId > 0) {
            if ((int)smsWalletAccount($tenantId)['enabled'] !== 1) {
                return 'SMS is not switched on for this company. Please contact your provider.';
            }
        }
        if ($kind === 'automatic' && !smsEventEnabled($event)) {
            return "Automatic SMS for '$event' is switched off for this company.";
        }
        return null;
    }
}

if (!function_exists('smsWalletSentToday')) {
    /** Parts a company has sent or holds today (database clock). */
    function smsWalletSentToday(int $tenantId): int
    {
        $st = getControlPdo()->prepare("SELECT COALESCE(SUM(COALESCE(parts, parts_held)), 0) FROM sms_messages
                                         WHERE tenant_id = ? AND created_at >= CURDATE() AND status IN ('holding','sent','delivered','undelivered','unknown')");
        $st->execute([$tenantId]);
        return (int)$st->fetchColumn();
    }
}

if (!function_exists('smsWalletBatchRefusal')) {
    /**
     * Before queueing a batch (bulk, many reminders): does $parts fit the company's balance and today's ceiling?
     * A batch that does not fit is refused whole, saying what is missing (A12). Null = it fits right now.
     */
    function smsWalletBatchRefusal(int $tenantId, int $parts, string $contextType = 'bulk_sms'): ?string
    {
        [$kind, $event] = smsKindFor($contextType);
        if ($why = smsWalletRefusalBeforeHold($tenantId, $kind, $event)) return $why;
        $balance = smsWalletBalance($tenantId);
        if ($parts > $balance) return 'Not enough SMS: this needs ' . number_format($parts) . ', the balance is ' . number_format($balance)
                                    . ' (' . number_format($parts - $balance) . ' short). Ask your provider for more SMS.';
        $ceiling = (int)smsWalletSetting('sms_company_daily_ceiling');
        $today = smsWalletSentToday($tenantId);
        if ($ceiling > 0 && $today + $parts > $ceiling) {
            return 'Over today\'s limit: ' . number_format($today) . ' SMS already sent today, the limit is ' . number_format($ceiling)
                 . '. Send fewer now, or the rest tomorrow.';
        }
        return null;
    }
}

if (!function_exists('smsWalletSend')) {
    /**
     * Send one company message through the platform account, with hold/charge/release.
     *
     * $opts: outbox_id (required: the company's sms_outbox row), context_type, warehouse_id.
     * @return array{ok:bool, error:?string, already:bool, parts:?int, cost:?float, charge:?float,
     *               provider_message_id:?string, status:string, paid_by:?int, final:bool}
     */
    function smsWalletSend(int $tenantId, string $msisdn, string $body, array $opts): array
    {
        $out = ['ok' => false, 'error' => null, 'already' => false, 'parts' => null, 'cost' => null, 'charge' => null,
                'provider_message_id' => null, 'status' => 'refused', 'paid_by' => null, 'final' => true];
        $outboxId = (int)($opts['outbox_id'] ?? 0);
        if ($outboxId <= 0) { $out['error'] = 'The message has no outbox record, so it cannot be accounted for.'; return $out; }
        [$kind, $event] = smsKindFor($opts['context_type'] ?? null);
        $warehouseId = isset($opts['warehouse_id']) && $opts['warehouse_id'] ? (int)$opts['warehouse_id'] : null;

        if ($why = smsWalletRefusalBeforeHold($tenantId, $kind, $event)) { $out['error'] = $why; return $out; }

        [$sender, $text] = smsWalletSender($tenantId, $kind, $body);
        $parts = max(1, (int)smsSegments($text)['segments']);
        if ($parts > smsMaxParts()) {
            $out['error'] = "The message is too long ($parts SMS parts; at most " . smsMaxParts() . ').';
            return $out;
        }
        $cost  = (float)smsWalletSetting('sms_cost_per_part');
        $mode  = smsPlatformMode();
        $reference = smsPlatformReference($tenantId, $outboxId);

        smsWalletEnsureAccount($tenantId);
        smsWalletEnsureAccount(0);
        $prov = smsProviderBalanceCached(300);   // BEFORE the lock: it may be an HTTP call
        $ctl = getControlPdo();
        $ctl->beginTransaction();
        try {
            // Lock the reserve and the company row, always in this order (no deadlock between two sends).
            $lock = $ctl->prepare('SELECT * FROM sms_accounts WHERE tenant_id IN (0, ?) ORDER BY tenant_id FOR UPDATE');
            $lock->execute([$tenantId]);
            $accounts = [];
            foreach ($lock->fetchAll(PDO::FETCH_ASSOC) as $a) $accounts[(int)$a['tenant_id']] = $a;

            // Never twice: the message's own row.
            $st = $ctl->prepare('SELECT * FROM sms_messages WHERE tenant_id = ? AND outbox_id = ? FOR UPDATE');
            $st->execute([$tenantId, $outboxId]);
            $msg = $st->fetch(PDO::FETCH_ASSOC);
            if ($msg && in_array($msg['status'], ['sent', 'delivered', 'undelivered'], true)) {
                $ctl->commit();
                return ['ok' => true, 'error' => null, 'already' => true, 'parts' => (int)$msg['parts'], 'cost' => null,
                        'charge' => null, 'provider_message_id' => $msg['provider_message_id'], 'status' => $msg['status'],
                        'paid_by' => (int)$msg['paid_by'], 'final' => true];
            }
            if ($msg && in_array($msg['status'], ['holding', 'unknown'], true)) {
                $ctl->commit();
                $out['error'] = 'An earlier attempt of this message has no known outcome yet; it is not resent (that could charge twice).';
                $out['status'] = $msg['status'];
                return $out;
            }

            // Runaway sending: the company's daily ceiling.
            if ($tenantId > 0) {
                $ceiling = (int)smsWalletSetting('sms_company_daily_ceiling');
                if ($ceiling > 0 && smsWalletSentToday($tenantId) + $parts > $ceiling) {
                    $ctl->commit();
                    smsWalletCeilingAlert($tenantId, $ceiling);
                    $out['error'] = "This company reached today's SMS limit ($ceiling). Sending resumes tomorrow, or the provider can raise it.";
                    return $out;
                }
            }

            // Who pays: the company; for an essential message the reserve, only when switched on for this company.
            $payer = null; $payerPrice = 0.0;
            $balance = smsWalletBalance($tenantId);
            if ($tenantId === 0 || $balance >= $parts) {
                $payer = $tenantId;
                $payerPrice = $tenantId === 0 ? $cost : (float)($accounts[$tenantId]['price'] ?? smsWalletSetting('sms_default_price'));
            } elseif ($kind === 'essential' && (int)($accounts[$tenantId]['essential_fallback'] ?? 0) === 1) {
                $why = smsWalletReserveRefusal($tenantId, $parts, true);
                if ($why === null) { $payer = 0; $payerPrice = $cost; }
                else { $ctl->commit(); $out['error'] = 'No SMS left, and the reserve cannot cover it: ' . $why; return $out; }
            }
            if ($payer === null) {
                $ctl->commit();
                $out['error'] = $balance <= 0 ? 'No SMS left. Please ask your provider for more SMS.'
                                              : "Not enough SMS: $balance left, this message needs $parts.";
                return $out;
            }
            if ($payer === 0 && $tenantId === 0 && ($why = smsWalletReserveRefusal(0, $parts, false))) {
                $ctl->commit(); $out['error'] = $why; return $out;
            }

            // NextSMS itself must hold enough (a known balance only; an unreadable one is left to NextSMS to refuse).
            if ($prov !== null && $prov < $parts * $cost) {
                $ctl->commit();
                smsPlatformAlert('NextSMS balance too low to send', 'A message was stopped: NextSMS holds TZS ' . number_format($prov, 2) . '. Top up NextSMS.');
                $out['error'] = 'SMS sending is paused by the provider (its SMS account is low). Please try again later.';
                $out['final'] = false;
                return $out;
            }

            // HOLD
            if ($msg) {
                $ctl->prepare("UPDATE sms_messages SET status = 'holding', reason = NULL, parts_held = ?, parts = NULL, cost = NULL,
                                      paid_by = ?, price = ?, sender = ?, mode = ?, attempts = attempts + 1, done_at = NULL
                                WHERE id = ?")
                    ->execute([$parts, $payer, $payerPrice, $sender, $mode, (int)$msg['id']]);
                $messageId = (int)$msg['id'];
            } else {
                $ctl->prepare('INSERT INTO sms_messages (reference, tenant_id, outbox_id, warehouse_id, paid_by, kind, event, recipient_masked,
                                                         sender, mode, parts_held, price, status, attempts)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'holding\', 1)')
                    ->execute([$reference, $tenantId, $outboxId, $warehouseId, $payer, $kind, mb_substr($event, 0, 60),
                               smsMaskNumber($msisdn), $sender, $mode, $parts, $payerPrice]);
                $messageId = (int)$ctl->lastInsertId();
            }
            smsWalletLedgerAdd($payer, 'hold', -$parts, 0.0, $messageId, $reference);
            $ctl->commit();
        } catch (Throwable $e) {
            if ($ctl->inTransaction()) $ctl->rollBack();
            $out['error'] = 'Could not reserve the SMS: ' . $e->getMessage();
            $out['final'] = false;
            return $out;
        }

        // SEND (no lock held while NextSMS works)
        $r = smsPlatformSend($sender, [$msisdn], $text, $reference);
        $one = $r['results'][$msisdn] ?? (count($r['results']) === 1 ? reset($r['results']) : null);

        // CHARGE or RELEASE
        $ctl->beginTransaction();
        try {
            if ($r['error'] === null && $one !== null && $one['ok']) {
                $charged = max(1, (int)($one['parts'] ?? $parts));
                smsWalletLedgerAdd($payer, 'release', $parts, 0.0, $messageId, $reference);
                smsWalletLedgerAdd($payer, 'charge', -$charged, $charged * $payerPrice, $messageId, $reference);
                $ctl->prepare("UPDATE sms_messages SET status = 'sent', parts = ?, cost = ?, provider_message_id = ?,
                                      sent_at = NOW(), reason = NULL WHERE id = ?")
                    ->execute([$charged, $one['price'] ?? $charged * $cost, $one['message_id'], $messageId]);
                $ctl->commit();
                if ($payer > 0 && is_file(__DIR__ . '/sms_notices.php')) {   // the company crossed its low level (phase 7)
                    require_once __DIR__ . '/sms_notices.php';
                    if (function_exists('smsNoticeLowCheck')) smsNoticeLowCheck($payer, $balance, smsWalletBalance($payer));
                }
                return ['ok' => true, 'error' => null, 'already' => false, 'parts' => $charged,
                        'cost' => $one['price'] ?? $charged * $cost, 'charge' => $charged * $payerPrice,
                        'provider_message_id' => $one['message_id'], 'status' => 'sent', 'paid_by' => $payer, 'final' => true];
            }
            $unknown = $r['error'] !== null && empty($r['refused']) && ($r['http'] === 0 || $r['http'] >= 500);
            if ($unknown) {
                // No answer: NextSMS may have sent it. Keep the hold; never resend blindly (core/sms_delivery.php settles it).
                $ctl->prepare("UPDATE sms_messages SET status = 'unknown', reason = ? WHERE id = ?")
                    ->execute([mb_substr('No clear answer from NextSMS: ' . $r['error'], 0, 255), $messageId]);
                $ctl->commit();
                $out['status'] = 'unknown';
                $out['error'] = 'NextSMS did not answer clearly; the SMS stay reserved until the outcome is known. (' . $r['error'] . ')';
                $out['final'] = false;
                return $out;
            }
            $reason = $r['error'] ?? ($one === null ? 'NextSMS gave no result for this number' : $one['reason']);
            smsWalletLedgerAdd($payer, 'release', $parts, 0.0, $messageId, $reference);
            $ctl->prepare("UPDATE sms_messages SET status = ?, reason = ?, done_at = NOW(), provider_message_id = ? WHERE id = ?")
                ->execute([$one !== null ? 'rejected' : 'failed', mb_substr((string)$reason, 0, 255), $one['message_id'] ?? null, $messageId]);
            $ctl->commit();
            $out['status'] = $one !== null ? 'rejected' : 'failed';
            $out['error'] = 'Not sent: ' . $reason;
            // A refused number (DND, invalid) will be refused again; a refused request (a 4xx) may be retried.
            $out['final'] = $one !== null;
            return $out;
        } catch (Throwable $e) {
            if ($ctl->inTransaction()) $ctl->rollBack();
            $out['status'] = 'unknown';
            $out['error'] = 'The outcome could not be recorded: ' . $e->getMessage();
            $out['final'] = false;
            return $out;
        }
    }
}

if (!function_exists('smsWalletReserveRefusal')) {
    /**
     * Why the reserve cannot pay $parts now, or null: its balance, its monthly cap and — for a company's essential
     * fallback — the per-company daily cap. Alerts at 80% of the monthly cap. Call inside the send's lock.
     */
    function smsWalletReserveRefusal(int $forTenant, int $parts, bool $essentialFallback): ?string
    {
        if (smsWalletBalance(0) < $parts) return 'the platform reserve is empty.';
        $cap = (int)smsWalletSetting('sms_reserve_monthly_cap');
        $used = smsWalletReserveUsedThisMonth();
        if ($cap <= 0 || $used + $parts > $cap) return "the reserve's monthly limit ($cap SMS) is reached.";
        if ($used + $parts >= (int)ceil($cap * 0.8) && $used < (int)ceil($cap * 0.8)) {
            smsPlatformAlert('Platform SMS reserve at 80% of its monthly limit', "Used $used of $cap SMS this month.");
        }
        if ($essentialFallback) {
            $dayCap = (int)smsWalletSetting('sms_essential_fallback_cap');
            $st = getControlPdo()->prepare("SELECT COUNT(*) FROM sms_messages WHERE tenant_id = ? AND paid_by = 0 AND created_at >= CURDATE()
                                               AND status IN ('holding','sent','delivered','undelivered','unknown')");
            $st->execute([$forTenant]);
            if ((int)$st->fetchColumn() >= $dayCap) return "today's limit of $dayCap reserve-paid messages for this company is reached.";
        }
        return null;
    }
}

if (!function_exists('smsWalletReserveUsedThisMonth')) {
    /**
     * Parts the reserve paid this month, counting ones still held: hold + release + charge nets to the charge once
     * settled, to the hold while in flight — so two sends at once cannot both slip under the cap.
     */
    function smsWalletReserveUsedThisMonth(): int
    {
        return (int)getControlPdo()->query("SELECT COALESCE(-SUM(parts), 0) FROM sms_ledger WHERE tenant_id = 0
                                              AND type IN ('hold','release','charge') AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')")->fetchColumn();
    }
}

if (!function_exists('smsWalletCeilingAlert')) {
    /** Tell the operator once a day that a company hit its daily ceiling. */
    function smsWalletCeilingAlert(int $tenantId, int $ceiling): void
    {
        try {
            $key = 'sms_ceiling_alert_' . $tenantId;
            $today = (string)getControlPdo()->query('SELECT CURDATE()')->fetchColumn();
            if (smsWalletSetting($key) === $today) return;
            smsWalletSettingSet($key, $today);
            smsPlatformAlert('A company reached its daily SMS limit', "Company #$tenantId sent $ceiling SMS today; its SMS are paused until tomorrow.", $tenantId);
        } catch (Throwable $e) {
            error_log('smsWalletCeilingAlert: ' . $e->getMessage());
        }
    }
}

if (!function_exists('smsWalletSendOutboxRow')) {
    /**
     * core/sms.php's path: send one recorded company message (an sms_outbox row) through the wallet.
     * The caller records the outcome on the row.
     */
    function smsWalletSendOutboxRow(int $tenantId, array $row): array
    {
        return smsWalletSend($tenantId, (string)$row['recipient'], (string)$row['body'], [
            'outbox_id'    => (int)$row['id'],
            'context_type' => (string)($row['context_type'] ?? 'manual'),
            'warehouse_id' => $row['warehouse_id'] ?? null,
        ]);
    }
}
