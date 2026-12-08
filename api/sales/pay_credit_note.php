<?php
// File: api/sales/pay_credit_note.php
// scope-audit: skip — the sales_orders read only resolves the project tag for the
// ledger entry; access is already gated by canApprove + the note's own lifecycle.
// Settles an APPROVED credit note as a cash REFUND OUT to the customer:
//   Dr "Sales Returns & Allowances" (contra-revenue) / Cr Cash/Bank (Paid From)
// via the shared postOutflow() ledger helper, then marks the note 'paid'.
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/permissions.php';
require_once __DIR__ . '/../../core/payment_source.php';
require_once __DIR__ . '/../../core/money_guard.php';   // postOutflowOrFail / accountFundsWarning / requireCashBankAccount
require_once __DIR__ . '/../../core/vat.php';           // outputVatAccountId
require_once __DIR__ . '/../../core/sales_posting.php'; // postCreditNoteRefundVat / creditNoteRestockCost

header('Content-Type: application/json');

if (!isAuthenticated()) { echo json_encode(['success' => false, 'message' => 'Unauthorized']); exit; }
// Payment is a senior, post-approval action — gated with canApprove (no separate
// can_post column exists in role_permissions).
if (!canApprove('credit_notes')) { http_response_code(403); echo json_encode(['success' => false, 'message' => t('Permission denied')]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'message' => t('Method not allowed')]); exit; }
csrf_check();

global $pdo;
$id          = intval($_POST['credit_note_id'] ?? 0);
$paidFrom    = intval($_POST['paid_from_account_id'] ?? 0);
$reference   = trim($_POST['payment_reference'] ?? '');

if ($id <= 0)       { echo json_encode(['success' => false, 'message' => t('Invalid credit note ID')]); exit; }
if ($paidFrom <= 0) { echo json_encode(['success' => false, 'message' => t('Select the Paid From account')]); exit; }

try {
    $stmt = $pdo->prepare("
        SELECT cn.*, c.customer_name
          FROM credit_notes cn
          LEFT JOIN customers c ON cn.customer_id = c.customer_id
         WHERE cn.credit_note_id = ?
    ");
    $stmt->execute([$id]);
    $cn = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$cn || $cn['status'] === 'deleted') { echo json_encode(['success' => false, 'message' => t('Credit note not found')]); exit; }
    if ($cn['status'] === 'paid') { echo json_encode(['success' => false, 'message' => t('This credit note is already refunded.')]); exit; }
    if ($cn['status'] !== 'approved') { echo json_encode(['success' => false, 'message' => t('Only an approved credit note can be refunded.')]); exit; }

    $amount = (float)$cn['grand_total'];
    if ($amount <= 0) { echo json_encode(['success' => false, 'message' => t('Credit note amount must be greater than zero.')]); exit; }

    // Contra-revenue debit account (seeded by the foundation migration)
    $sraAccountId = (int)getSetting('default_sales_returns_account_id', 0);
    if ($sraAccountId <= 0) {
        echo json_encode(['success' => false, 'message' => t('Refund account is not configured (default_sales_returns_account_id).')]);
        exit;
    }

    // Resolve project tag via the linked sales return → sales order (if any)
    $projectId = null;
    if (!empty($cn['sales_return_id'])) {
        $p = $pdo->prepare("SELECT so.project_id FROM sales_returns sr
                              LEFT JOIN sales_orders so ON sr.sales_order_id = so.sales_order_id
                             WHERE sr.sales_return_id = ?");
        $p->execute([(int)$cn['sales_return_id']]);
        $projectId = ($v = $p->fetchColumn()) ? (int)$v : null;
    }

    // MONEY-SAFETY (Step 11, I3 "warn but allow"): note a short balance, never block.
    $funds_warn = accountFundsWarning($pdo, $paidFrom, $amount);

    // Wrap the refund post + status update in ONE transaction, and FAIL LOUDLY with the
    // specific reason (postOutflowOrFail also validates the Paid-From is a real cash/bank
    // account). A failure rolls back rather than marking the note refunded off-book.
    $pdo->beginTransaction();

    $desc = "Credit note refund {$cn['credit_note_number']} — " . ($cn['customer_name'] ?? 'customer');

    // VAT-aware refund (account_financial.md #3): a sales return reverses the Output VAT
    // originally charged, so a VAT credit note posts a 3-leg split — Dr Sales Returns
    // (net) / Dr Output VAT (tax) / Cr Cash (gross) — instead of debiting Sales Returns
    // by the gross (which left the VAT owed to TRA). A no-VAT note keeps the original
    // 2-leg postOutflow path (zero regression).
    $cnTax = round((float)($cn['total_tax'] ?? 0), 2);
    $cnNet = round($amount - $cnTax, 2);
    if ($cnTax > 0 && $cnNet > 0) {
        $outVat = outputVatAccountId($pdo);
        if (!$outVat) {
            throw new Exception(t('Output VAT account is not configured — cannot reverse the VAT on this refund. Ask an admin to set it before refunding a VAT credit note.'));
        }
        requireCashBankAccount($pdo, $paidFrom, t('Paid From'));   // money-safety: real cash/bank only
        $txnId = postCreditNoteRefundVat($pdo, $cn['credit_note_number'], $paidFrom, $sraAccountId, (int)$outVat,
                                         $amount, $cnTax, $cn['credit_date'], $desc, $projectId, (int)$_SESSION['user_id']);
        if (!$txnId) {
            throw new Exception(t('The VAT refund could not be posted to the ledger. Nothing was saved.'));
        }
    } else {
        $txnId = postOutflowOrFail($pdo, 'credit_note_refund', $paidFrom, $sraAccountId,
                             $amount, $cn['credit_date'], $cn['credit_note_number'], $desc, $projectId);
    }

    $pdo->prepare("
        UPDATE credit_notes
           SET status = 'paid', paid_by = ?, paid_at = NOW(),
               paid_from_account_id = ?, payment_transaction_id = ?, payment_reference = ?, updated_at = NOW()
         WHERE credit_note_id = ?
    ")->execute([$_SESSION['user_id'], $paidFrom, $txnId, ($reference !== '' ? $reference : null), $id]);

    // Restock the returned stocked goods on the ledger — the contra of the original
    // sale's COGS:  Dr Inventory / Cr Cost of Goods Sold  (cost of returned products).
    // Without this leg the credit-note path understated Inventory and overstated COGS
    // on the statements. Mirrors postPosReturn()'s restock leg; best-effort + idempotent
    // (entity_type='credit_note_cogs'); a service / price-adjustment note (no product)
    // computes a zero cost and posts nothing.
    require_once __DIR__ . '/../../core/sales_posting.php';
    $restockCost   = creditNoteRestockCost($pdo, $id);
    $restockResult = postCreditNoteRestock($pdo, $id, $restockCost, $cn['credit_date'], $projectId, (int)$_SESSION['user_id']);

    $pdo->commit();

    require_once __DIR__ . '/../../helpers.php';
    $user_name = $_SESSION['username'] ?? 'User';
    logActivity($pdo, $_SESSION['user_id'], 'Refund Credit Note',
        "$user_name refunded Credit Note #{$cn['credit_note_number']} (" . bmsCompanyCurrency() . " " . number_format($amount, 2) . ")");
    if (function_exists('logAudit')) {
        logAudit($pdo, $_SESSION['user_id'], 'credit_note_paid', [
            'entity_type' => 'credit_note', 'entity_id' => $id,
            'old_values'  => ['status' => 'approved'],
            'new_values'  => ['status' => 'paid', 'amount' => $amount, 'paid_from_account_id' => $paidFrom, 'transaction_id' => $txnId],
        ]);
    }

    $msg = t('Refund recorded. Credit note marked as paid.');
    if ($funds_warn) $msg .= ' ' . $funds_warn;
    // Surface a stock-restock posting failure (cost existed but the Dr Inventory / Cr
    // COGS leg did not post) so an under-stated Inventory can't slip by unnoticed.
    $restock_warn = ($restockCost > 0 && empty($restockResult['posted']))
        ? t('Note: inventory/COGS restock could not be posted (') . ($restockResult['reason'] ?? 'unknown') . t('). Inventory may be understated until corrected.')
        : null;
    if ($restock_warn) $msg .= ' ' . $restock_warn;
    echo json_encode(['success' => true, 'message' => $msg, 'funds_warning' => $funds_warn, 'restock_warning' => $restock_warn]);
} catch (Exception $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('pay_credit_note error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
