<?php
/**
 * core/money_in_posting.php
 * -------------------------
 * B1 (money_plan.md): post MONEY-IN events (customer invoice payments, multi-invoice
 * receipts, recognised revenue) as ONE balanced double-entry into the canonical ledger
 * (journal_entries) via postLedgerEntry — so the cash/bank account is debited and the
 * matching credit (Accounts Receivable, or Income) is recorded in the SAME ledger the
 * Balance Sheet reads.
 *
 *   Dr  <Received-Into bank/cash>  (net of any WHT)
 *   Dr  WHT Receivable             (withheld amount, if any)          ← existing sales-side WHT
 *     Cr <credit account>          (gross: AR for payments, Income for revenue)
 *
 * Idempotent on (entity_type, entity_id) — re-running never double-posts, so the two
 * payment paths (record_payment.php + save_receipt.php) are safe together.
 *
 * Joins the caller's open transaction; never touches accounts.current_balance (the GL is
 * the single source of truth). Reversal = a contra entry, handled by the caller on void.
 */

require_once __DIR__ . '/ledger_post.php';   // postLedgerEntry
require_once __DIR__ . '/gl_accounts.php';   // arAccountId, bankAccountResolve, gl_account_active

if (!function_exists('postDepositEntry')) {
    /**
     * Generic money-in posting: Dr bank (net) [+ Dr WHT] / Cr <creditAccountId> (gross).
     *
     * @param string  $entityType   'payment' | 'revenue' (idempotency key)
     * @param int     $entityId     the source-document id
     * @param int     $bankAccountId chosen Received-Into cash/bank account
     * @param int     $creditAccountId AR (payments) or Income (revenue)
     * @param float   $amount       gross amount received (what the customer paid / revenue value)
     * @param float   $whtAmount    sales-side WHT withheld by the customer (0 if none)
     * @param ?int    $whtAccountId WHT Receivable account (required when $whtAmount > 0)
     * @return array ['posted'=>bool,'reason'=>string,'entry_id'?:int,'existing_entry_id'?:int]
     */
    function postDepositEntry(
        PDO $pdo, string $entityType, int $entityId,
        int $bankAccountId, int $creditAccountId, float $amount,
        string $date, ?string $reference, string $description,
        ?int $projectId, int $userId,
        float $whtAmount = 0.0, ?int $whtAccountId = null, ?int $warehouseId = null
    ): array {
        if ($entityId <= 0)               return ['posted' => false, 'reason' => 'invalid_entity'];
        $amount = round($amount, 2);
        if ($amount <= 0)                 return ['posted' => false, 'reason' => 'no_amount'];

        // Idempotency — already posted for this document?
        $chk = $pdo->prepare("SELECT entry_id FROM journal_entries
                               WHERE entity_type = ? AND entity_id = ? AND status = 'posted' LIMIT 1");
        $chk->execute([$entityType, $entityId]);
        if ($existing = $chk->fetchColumn()) {
            return ['posted' => false, 'reason' => 'already_posted', 'existing_entry_id' => (int)$existing];
        }

        // Received-Into must be an active account (the picker already constrains it to
        // cash/bank; we accept any active account so a legit deposit is never blocked).
        if (!gl_account_active($pdo, $bankAccountId))  return ['posted' => false, 'reason' => 'bank_account_invalid'];
        if (!gl_account_active($pdo, $creditAccountId)) return ['posted' => false, 'reason' => 'credit_account_not_configured'];

        $wht = ($whtAmount > 0 && $whtAccountId && gl_account_active($pdo, $whtAccountId)) ? round($whtAmount, 2) : 0.0;
        $net = round($amount - $wht, 2);
        if ($wht > 0 && $net <= 0)         return ['posted' => false, 'reason' => 'wht_exceeds_amount'];

        $date = preg_match('/^\d{4}-\d{2}-\d{2}/', (string)$date) ? substr((string)$date, 0, 10) : date('Y-m-d');
        $pid  = ($projectId !== null && $projectId !== 0) ? (int)$projectId : null;

        $lines = [['account_id' => $bankAccountId, 'type' => 'debit', 'amount' => $net, 'description' => $description]];
        if ($wht > 0) {
            $lines[] = ['account_id' => (int)$whtAccountId, 'type' => 'debit', 'amount' => $wht, 'description' => 'WHT receivable (withheld by customer)'];
        }
        $lines[] = ['account_id' => $creditAccountId, 'type' => 'credit', 'amount' => $amount, 'description' => $description];

        $whId = ($warehouseId !== null && $warehouseId !== 0) ? (int)$warehouseId : null;
        $entryId = postLedgerEntry($pdo, $description, $lines, $pid, $entityId, $entityType, $date, $userId, $whId);
        return ['posted' => true, 'reason' => 'posted', 'entry_id' => (int)$entryId];
    }
}

if (!function_exists('postPaymentReceived')) {
    /**
     * IN-1 / IN-2 — a customer payment that clears Accounts Receivable.
     *   Dr Received-Into (net) [+ Dr WHT Receivable] / Cr Accounts Receivable (gross)
     * Resolves AR via gl_accounts (no dependence on the empty journal_mappings row).
     */
    function postPaymentReceived(
        PDO $pdo, int $paymentId, int $receivedIntoAccountId, float $amount,
        string $date, ?string $reference, string $description, ?int $projectId, int $userId,
        float $whtAmount = 0.0, ?int $whtAccountId = null, ?int $warehouseId = null
    ): array {
        $ar = arAccountId($pdo);
        if (!$ar) return ['posted' => false, 'reason' => 'credit_account_not_configured'];
        return postDepositEntry($pdo, 'payment', $paymentId, $receivedIntoAccountId, (int)$ar,
            $amount, $date, $reference, $description, $projectId, $userId, $whtAmount, $whtAccountId, $warehouseId);
    }
}

if (!function_exists('postReceiptByDimension')) {
    /**
     * A multi-invoice receipt (save_receipt.php) posted so each invoice's share lands
     * on that invoice's own project and warehouse:
     *
     *   one entry per (project, warehouse) group:  Dr Received-Into / Cr Accounts Receivable
     *
     * All entries carry entity_type='payment', entity_id=$paymentId, so they read as the
     * one receipt; reversePaymentReceived() reverses every one of them on void. When all
     * the invoices share one project and warehouse this is exactly one entry, as before.
     * Idempotent: if any entry already exists for the receipt, nothing is posted.
     *
     * @param array $groups list of ['project_id'=>?int,'warehouse_id'=>?int,'amount'=>float,'label'=>string]
     * @return array ['posted'=>bool,'reason'=>string,'entry_id'?:int,'entry_ids'?:int[]]
     */
    function postReceiptByDimension(
        PDO $pdo, int $paymentId, int $receivedIntoAccountId, array $groups,
        string $date, string $description, int $userId
    ): array {
        if ($paymentId <= 0) return ['posted' => false, 'reason' => 'invalid_entity'];
        $ar = arAccountId($pdo);
        if (!$ar) return ['posted' => false, 'reason' => 'credit_account_not_configured'];
        if (!gl_account_active($pdo, $receivedIntoAccountId)) return ['posted' => false, 'reason' => 'bank_account_invalid'];
        if (!gl_account_active($pdo, (int)$ar))               return ['posted' => false, 'reason' => 'credit_account_not_configured'];

        $chk = $pdo->prepare("SELECT entry_id FROM journal_entries WHERE entity_type='payment' AND entity_id=? AND status='posted' LIMIT 1");
        $chk->execute([$paymentId]);
        if ($existing = $chk->fetchColumn()) {
            return ['posted' => false, 'reason' => 'already_posted', 'existing_entry_id' => (int)$existing];
        }

        $groups = array_values(array_filter($groups, fn($g) => round((float)($g['amount'] ?? 0), 2) > 0));
        if (!$groups) return ['posted' => false, 'reason' => 'no_amount'];

        $date = preg_match('/^\d{4}-\d{2}-\d{2}/', $date) ? substr($date, 0, 10) : date('Y-m-d');
        $ids  = [];
        foreach ($groups as $g) {
            $amt  = round((float)$g['amount'], 2);
            $pid  = !empty($g['project_id'])   ? (int)$g['project_id']   : null;
            $whId = !empty($g['warehouse_id']) ? (int)$g['warehouse_id'] : null;
            $desc = count($groups) > 1 && !empty($g['label']) ? "$description ({$g['label']})" : $description;
            $lines = [
                ['account_id' => $receivedIntoAccountId, 'type' => 'debit',  'amount' => $amt, 'description' => $desc],
                ['account_id' => (int)$ar,               'type' => 'credit', 'amount' => $amt, 'description' => $desc],
            ];
            $ids[] = (int)postLedgerEntry($pdo, $desc, $lines, $pid, $paymentId, 'payment', $date, $userId, $whId);
        }
        return ['posted' => true, 'reason' => 'posted', 'entry_id' => $ids[0], 'entry_ids' => $ids];
    }
}

if (!function_exists('depositPostReasonMessage')) {
    /**
     * Map a postDepositEntry()/postPaymentReceived() failure reason to a clear,
     * user-facing message that states the REAL issue. 'already_posted' is NOT a
     * failure (idempotent) — the caller handles that before calling this.
     */
    function depositPostReasonMessage(string $reason): string
    {
        switch ($reason) {
            case 'no_amount':                     return 'The amount received must be greater than zero.';
            case 'bank_account_invalid':          return 'The received-into account is not an active account — money cannot be recorded against it.';
            case 'credit_account_not_configured': return 'The Accounts Receivable (or income) control account is not configured. Ask an admin to set it before recording this receipt.';
            case 'wht_exceeds_amount':            return 'The withheld tax cannot meet or exceed the amount received.';
            case 'invalid_entity':                return 'The receipt could not be linked to its source record — nothing was saved.';
            default:                              return "The receipt could not be posted to the ledger (reason: $reason). Nothing was saved.";
        }
    }
}

if (!function_exists('paymentReceivedReversed')) {
    /** True if the receipt entry for this payment has already been reversed. */
    function paymentReceivedReversed(PDO $pdo, int $paymentId): bool
    {
        $s = $pdo->prepare("SELECT 1 FROM journal_entries WHERE entity_type='payment_void' AND entity_id=? AND status='posted' LIMIT 1");
        $s->execute([$paymentId]);
        return (bool)$s->fetchColumn();
    }
}

if (!function_exists('reversePaymentReceived')) {
    /**
     * IN-1/IN-2 reversal (account_financial.md #12a) — void a customer receipt by
     * posting the exact contra of the original 'payment' entry, with every leg flipped:
     *
     *   Original:  Dr Received-Into (net) [+ Dr WHT Receivable] / Cr Accounts Receivable (gross)
     *   Reversal:  Cr Received-Into (net) [+ Cr WHT Receivable] / Dr Accounts Receivable (gross)
     *
     * Posted as entity_type='payment_void' — one contra per original entry (a receipt split
     * across projects/warehouses has several). Idempotent. Best-effort — never throws.
     * The caller (void_payment.php) also flips the payment status, recomputes the
     * invoice(s), and reverses the bank-register deposit.
     *
     * @return array ['reversed'=>bool, 'reason'=>string, 'entry_id'?=>int]
     */
    function reversePaymentReceived(PDO $pdo, int $paymentId, int $userId): array
    {
        $out = ['reversed' => false, 'reason' => ''];
        if ($paymentId <= 0) { $out['reason'] = 'invalid_payment'; return $out; }

        // A receipt split across projects/warehouses has one 'payment' entry per group
        // (postReceiptByDimension) — reverse each, keeping its own project and warehouse.
        $s = $pdo->prepare("SELECT entry_id FROM journal_entries WHERE entity_type='payment' AND entity_id=? AND status='posted' ORDER BY entry_id");
        $s->execute([$paymentId]);
        $origIds = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        if (!$origIds) { $out['reason'] = 'no_payment_entry'; return $out; }

        if (paymentReceivedReversed($pdo, $paymentId)) {
            $out['reversed'] = true; $out['reason'] = 'already_reversed'; return $out;
        }

        $plans = [];
        foreach ($origIds as $origId) {
            $rows = $pdo->query("SELECT account_id, type, amount FROM journal_entry_items WHERE entry_id = $origId")->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) { $out['reason'] = 'no_lines'; return $out; }
            $hdr = $pdo->query("SELECT entry_date, project_id, warehouse_id FROM journal_entries WHERE entry_id = $origId")->fetch(PDO::FETCH_ASSOC);
            $lines = [];
            foreach ($rows as $r) {
                $lines[] = [
                    'account_id'  => (int)$r['account_id'],
                    'type'        => $r['type'] === 'debit' ? 'credit' : 'debit',
                    'amount'      => (float)$r['amount'],
                    'description' => 'Payment reversal — receipt voided',
                ];
            }
            $plans[] = [
                'lines' => $lines,
                'pid'   => isset($hdr['project_id'])   && $hdr['project_id']   !== null ? (int)$hdr['project_id']   : null,
                'whId'  => isset($hdr['warehouse_id']) && $hdr['warehouse_id'] !== null ? (int)$hdr['warehouse_id'] : null,
            ];
        }

        try {
            $ids = [];
            foreach ($plans as $pl) {
                $ids[] = postLedgerEntry($pdo, "Payment #$paymentId voided — receipt reversed",
                    $pl['lines'], $pl['pid'], $paymentId, 'payment_void', date('Y-m-d'), $userId, $pl['whId']);
            }
            $out['reversed'] = true; $out['reason'] = 'reversed'; $out['entry_id'] = $ids[0]; $out['entry_ids'] = $ids;
        } catch (Throwable $e) {
            error_log("reversePaymentReceived $paymentId: " . $e->getMessage());
            $out['reason'] = 'reverse_error';
        }
        return $out;
    }
}

