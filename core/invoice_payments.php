<?php
/**
 * core/invoice_payments.php — one answer to "what was paid on THIS invoice".
 *
 * A customer payment (payments row) reaches invoices in two ways:
 *   - Record Payment (payment_create → record_payment.php): one invoice, linked by
 *     payments.invoice_id, NO payment_allocations rows.
 *   - Receive Payment (receive_payment → save_receipt.php) and applied advances
 *     (apply_customer_advance.php): one payment_allocations row per invoice it
 *     settles. payments.invoice_id then holds only the FIRST invoice, kept for old
 *     reports — it is not the invoice the whole amount belongs to.
 *
 * Reading payments.invoice_id alone therefore puts a whole split receipt on its
 * first invoice and nothing on the others. Everything here counts each invoice's
 * own share instead:
 *     allocation rows (target_type = 'invoice')  +  unsplit payments (no allocation rows)
 * — the same rule save_receipt / void_payment / apply_customer_advance already use
 * to recompute an invoice's balance.
 */

if (!function_exists('invoiceAppliedPaymentsSql')) {

    /**
     * Derived table for SQL: one row per (invoice, payment) share, with columns
     *   invoice_id, payment_id, amount (this invoice's share), status, payment_date.
     * Use it where a query used `payments p ON p.invoice_id = i.invoice_id`, e.g.
     *   "LEFT JOIN " . invoiceAppliedPaymentsSql() . " p ON i.invoice_id = p.invoice_id AND p.status = 'completed'"
     * Status is the parent payment's, so callers keep filtering on 'completed'.
     */
    function invoiceAppliedPaymentsSql(): string
    {
        return "(SELECT pa.target_id AS invoice_id, pa.payment_id, pa.allocated_amount AS amount,
                        pp.status, pp.payment_date
                   FROM payment_allocations pa
                   JOIN payments pp ON pp.payment_id = pa.payment_id
                  WHERE pa.target_type = 'invoice'
                 UNION ALL
                 SELECT pp.invoice_id, pp.payment_id, pp.amount, pp.status, pp.payment_date
                   FROM payments pp
                  WHERE pp.invoice_id IS NOT NULL
                    AND NOT EXISTS (SELECT 1 FROM payment_allocations x WHERE x.payment_id = pp.payment_id))";
    }

    /** Completed money applied to one invoice (its own share of every receipt). */
    function invoicePaidTotal(PDO $pdo, int $invoiceId): float
    {
        $st = $pdo->prepare("SELECT COALESCE(SUM(ap.amount), 0) FROM " . invoiceAppliedPaymentsSql() . " ap
                              WHERE ap.invoice_id = ? AND ap.status = 'completed'");
        $st->execute([$invoiceId]);
        return round((float)$st->fetchColumn(), 2);
    }

    /** True when any completed payment (single or split) has money on this invoice. */
    function invoiceHasPayments(PDO $pdo, int $invoiceId): bool
    {
        $st = $pdo->prepare("SELECT COUNT(*) FROM " . invoiceAppliedPaymentsSql() . " ap
                              WHERE ap.invoice_id = ? AND ap.status = 'completed'");
        $st->execute([$invoiceId]);
        return (int)$st->fetchColumn() > 0;
    }

    /**
     * Payments on one invoice (newest first) — every column of payments, plus:
     *   applied_amount         this invoice's share (equals amount for a single-invoice payment)
     *   split_count            how many invoices the payment was split across (0/1 = not split)
     *   received_account_name / received_account_code   the cash/bank account it went into
     * Voided payments are included (status 'cancelled') so the history stays complete.
     */
    function invoicePaymentRows(PDO $pdo, int $invoiceId): array
    {
        $st = $pdo->prepare("
            SELECT p.*, s.applied_amount,
                   (SELECT COUNT(DISTINCT pa2.target_id) FROM payment_allocations pa2
                     WHERE pa2.payment_id = p.payment_id AND pa2.target_type = 'invoice') AS split_count,
                   a.account_name AS received_account_name,
                   a.account_code AS received_account_code
              FROM (SELECT ap.payment_id, SUM(ap.amount) AS applied_amount
                      FROM " . invoiceAppliedPaymentsSql() . " ap
                     WHERE ap.invoice_id = ?
                  GROUP BY ap.payment_id) s
              JOIN payments p      ON p.payment_id = s.payment_id
              LEFT JOIN accounts a ON a.account_id = p.received_into_account_id
          ORDER BY p.payment_date DESC, p.payment_id DESC
        ");
        $st->execute([$invoiceId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The invoices one payment settled, with each invoice's share:
     *   [['invoice_id', 'invoice_number', 'amount', 'status', 'balance_due'], ...]
     */
    function paymentInvoiceShares(PDO $pdo, int $paymentId): array
    {
        $st = $pdo->prepare("
            SELECT i.invoice_id, i.invoice_number, ROUND(SUM(ap.amount), 2) AS amount, i.status, i.balance_due
              FROM " . invoiceAppliedPaymentsSql() . " ap
              JOIN invoices i ON i.invoice_id = ap.invoice_id
             WHERE ap.payment_id = ?
          GROUP BY i.invoice_id, i.invoice_number, i.status, i.balance_due
          ORDER BY i.invoice_date ASC, i.invoice_id ASC
        ");
        $st->execute([$paymentId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Re-derive an invoice's paid_amount / balance_due / status from its completed
     * shares. Status: 'paid' when settled, 'partial' when something is paid; with
     * nothing paid the current status is left as it is.
     * @return array{paid: float, status: string}
     */
    function recalcInvoicePaid(PDO $pdo, int $invoiceId, ?string $paymentDate = null): array
    {
        $paid = invoicePaidTotal($pdo, $invoiceId);
        $row  = $pdo->prepare("SELECT grand_total, status FROM invoices WHERE invoice_id = ?");
        $row->execute([$invoiceId]);
        $inv  = $row->fetch(PDO::FETCH_ASSOC);
        if (!$inv) return ['paid' => $paid, 'status' => ''];

        $grand  = (float)$inv['grand_total'];
        $status = $paid >= $grand - 0.01 ? 'paid' : ($paid > 0.01 ? 'partial' : (string)$inv['status']);

        $sql = "UPDATE invoices SET paid_amount = ?, balance_due = GREATEST(grand_total - ?, 0), status = ?"
             . ($paymentDate !== null ? ", payment_date = ?" : "")
             . ", updated_at = NOW() WHERE invoice_id = ?";
        $args = [$paid, $paid, $status];
        if ($paymentDate !== null) $args[] = $paymentDate;
        $args[] = $invoiceId;
        $pdo->prepare($sql)->execute($args);

        return ['paid' => $paid, 'status' => $status];
    }
}
