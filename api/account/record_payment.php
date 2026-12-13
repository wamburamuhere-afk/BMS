<?php
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/vendor_bridge.php';   // paid subscription invoice → tenant access
require_once __DIR__ . '/../../core/permissions.php';
require_once __DIR__ . '/../../core/auto_post_hook.php';
require_once __DIR__ . '/../../core/wht.php';
require_once __DIR__ . '/../../core/payment_source.php';
require_once __DIR__ . '/../../core/money_guard.php';    // requireCashBankAccount (money-safety)
require_once __DIR__ . '/../../core/bank_register.php';  // recordBankTransaction
require_once __DIR__ . '/../../core/invoice_payments.php'; // invoicePaidTotal (split receipts counted per invoice)

header('Content-Type: application/json');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if (!canEdit('invoices')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: You do not have permission to record payments for invoices')]);
    exit;
}

try {
    global $pdo;
    
    // Validate inputs
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception(t("Invalid request method"));
    }

    $invoice_id = intval($_POST['invoice_id'] ?? 0);
    $amount = floatval($_POST['amount'] ?? 0);
    $payment_date = $_POST['payment_date'] ?? date('Y-m-d');
    $payment_method = $_POST['payment_method'] ?? 'cash';
    $reference = $_POST['reference_number'] ?? '';
    $notes = $_POST['notes'] ?? '';
    $status = $_POST['status'] ?? 'completed'; // Default to completed if not set
    $user_id = $_SESSION['user_id'];
    $wht_rate_id              = !empty($_POST['wht_rate_id']) ? (int)$_POST['wht_rate_id'] : null;
    $received_into_account_id = !empty($_POST['received_into_account_id']) ? (int)$_POST['received_into_account_id'] : null;

    if ($invoice_id <= 0 || $amount <= 0) {
        throw new Exception(t("Invalid invoice ID or amount."));
    }

    // Phase C — block payment recording against invoices on projects not in user scope
    assertScopeForRecord('invoices', 'invoice_id', $invoice_id);
    
    // Check if invoice exists
    $stmt = $pdo->prepare("SELECT * FROM invoices WHERE invoice_id = ?");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$invoice) {
        throw new Exception(t("Invoice not found."));
    }

    if (!in_array($invoice['status'], ['approved', 'overdue', 'partial'], true)) {
        throw new Exception(t("Payment cannot be recorded — invoice must be approved, overdue, or partial."));
    }

    // Sales-side WHT (the customer withheld it from us → a receivable / tax credit).
    // Computed on the VAT-exclusive base (invoice subtotal), proportional to the
    // amount being settled so partial payments withhold proportionally.
    $wht_rate = $wht_rate_id ? whtRatePercent($pdo, $wht_rate_id) : 0.0;
    $grand    = (float)($invoice['grand_total'] ?? 0);
    $sub      = (float)($invoice['subtotal'] ?? 0);
    $prop     = ($grand > 0) ? min(1.0, $amount / $grand) : 1.0;
    $wht_base = round(($sub > 0 ? $sub : $amount) * $prop, 2);
    $wht_amt  = $wht_rate > 0 ? computeWht($wht_base, $wht_rate) : 0.0;
    $wht_acc  = $wht_amt > 0 ? whtReceivableAccountId($pdo) : null;
    if ($wht_amt > 0 && !$wht_acc) {
        throw new Exception(t("WHT was selected but no WHT Receivable account is configured. Ask an admin to set it in settings."));
    }
    if ($wht_amt > 0 && $wht_amt >= $amount) {
        throw new Exception(t("Withholding tax cannot meet or exceed the amount being settled."));
    }

    // MONEY-SAFETY (Step 4): a COMPLETED payment moves money now — it must land in a
    // real cash/bank account, or it never reaches the books. Throws the specific reason
    // (no account selected / not a cash-bank account); a pending (clearing) payment
    // moves no money yet, so the account is only enforced on completion.
    if ($status === 'completed') {
        $received_into_account_id = requireCashBankAccount($pdo, $received_into_account_id, 'Received-Into');
    }

    $pdo->beginTransaction();

    // NO OVERPAYMENT: the amount settled (gross, WHT included) may not exceed what is
    // still owed on this invoice. Read under a row lock so two people saving at once
    // cannot both pass. Owed = grand total − every completed share already on the
    // invoice (single payments, split receipts and applied deposits alike).
    $lockInv = $pdo->prepare("SELECT grand_total FROM invoices WHERE invoice_id = ? FOR UPDATE");
    $lockInv->execute([$invoice_id]);
    $outstanding = round((float)$lockInv->fetchColumn() - invoicePaidTotal($pdo, (int)$invoice_id), 2);
    if ($amount > $outstanding + 0.01) {
        throw new Exception(strtr(
            t('The amount ({0}) is more than the balance due on this invoice ({1}). Enter {1} or less.'),
            ['{0}' => number_format($amount, 2), '{1}' => number_format(max(0, $outstanding), 2)]
        ));
    }

    // Company-prefixed sequential payment number (BFS-PAY-0001), gap-free.
    require_once __DIR__ . '/../../core/code_generator.php';
    $payment_number = nextCode($pdo, 'PAY');

    // Insert Payment
    $stmt = $pdo->prepare("
        INSERT INTO payments (
            payment_number, invoice_id, customer_id, payment_date, amount, currency,
            payment_method, received_into_account_id, reference_number, notes, status,
            wht_rate_id, wht_base, wht_amount, wht_posted, created_by
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $payment_number,
        $invoice_id,
        $invoice['customer_id'],
        $payment_date,
        $amount,
        $invoice['currency'],
        $payment_method,
        $received_into_account_id,
        $reference,
        $notes,
        $status,
        ($wht_amt > 0 ? $wht_rate_id : null),
        ($wht_amt > 0 ? $wht_base   : null),
        ($wht_amt > 0 ? $wht_amt    : null),
        ($wht_amt > 0 ? $wht_amt    : null),
        $user_id
    ]);
    
    $payment_id = $pdo->lastInsertId();

    // Update Invoice Status ONLY if payment is completed
    if ($status === 'completed') {
        // Calculate new paid total — this invoice's own share of every completed payment.
        // (A Receive Payment receipt split across several invoices stores only its FIRST
        // invoice in payments.invoice_id; summing that column put the whole receipt on
        // that invoice. invoicePaidTotal() counts each invoice's allocated share.)
        $total_paid = invoicePaidTotal($pdo, (int)$invoice_id);
        
        // Determine new status
        $grand_total = floatval($invoice['grand_total']);
        $new_invoice_status = 'partial';
        
        if ($total_paid >= $grand_total - 0.01) { // Float tolerance
            $new_invoice_status = 'paid';
        }
        
        // Update Invoice
        $update_stmt = $pdo->prepare("
            UPDATE invoices 
            SET paid_amount = ?, 
                balance_due = grand_total - ?, 
                status = ?, 
                payment_date = ? 
            WHERE invoice_id = ?
        ");
        $update_stmt->execute([
            $total_paid, 
            $total_paid, 
            $new_invoice_status, 
            $payment_date, 
            $invoice_id
        ]);
    }

    // Handle Attachments (Sprint 3)
    if (isset($_FILES['attachments']) && !empty($_FILES['attachments']['name'][0])) {
        // Written path and STORED path must come from the same pair — see
        // core/tenant_bootstrap.php. Unprefixed on the legacy install.
        require_once __DIR__ . '/../../core/tenant_bootstrap.php';
        $upload_dir = bmsUploadsDir('finance/invoices');   // creates dir + .htaccess guard

        $attachment_names = $_POST['attachment_names'] ?? [];

        // Proof of payment can be shown to the customer (Billing → Payments), so only a
        // PDF or a photo is kept, checked by its real content (security.md §19).
        $allowedProof = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png'];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $checked = [];
        // Every file is checked before any is saved: one bad file and none are kept.
        for ($i = 0; $i < count($_FILES['attachments']['name']); $i++) {
            if ($_FILES['attachments']['error'][$i] !== UPLOAD_ERR_OK) continue;
            $original_name = (string)$_FILES['attachments']['name'][$i];
            $extension = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
            $real_mime = (string)$finfo->file($_FILES['attachments']['tmp_name'][$i]);
            if (!isset($allowedProof[$extension]) || $allowedProof[$extension] !== $real_mime) {
                throw new Exception(sprintf(t('"%s" is not allowed. Attach a PDF, JPG or PNG.'), $original_name));
            }
            if ((int)$_FILES['attachments']['size'][$i] > 10 * 1024 * 1024) {
                throw new Exception(sprintf(t('"%s" is larger than 10 MB.'), $original_name));
            }
            $checked[$i] = [$extension, $real_mime];
        }
        for ($i = 0; $i < count($_FILES['attachments']['name']); $i++) {
            if (isset($checked[$i])) {
                [$extension, $real_mime] = $checked[$i];
                $tmp_name = $_FILES['attachments']['tmp_name'][$i];
                $original_name = (string)$_FILES['attachments']['name'][$i];
                $size = (int)$_FILES['attachments']['size'][$i];

                $file_name = 'PAY_' . $payment_id . '_' . bin2hex(random_bytes(12)) . '.' . $extension;
                $file_path = bmsUploadsRel('finance/invoices') . $file_name;
                $dest_path = $upload_dir . $file_name;

                assertUploadWithinQuota($pdo, $size);
                if (move_uploaded_file($tmp_name, $dest_path)) {
                    $doc_name = mb_substr(trim(!empty($attachment_names[$i]) ? (string)$attachment_names[$i] : $original_name), 0, 200);

                    $attStmt = $pdo->prepare("
                        INSERT INTO payment_attachments (
                            payment_id, file_name, file_path, file_type, file_size,
                            uploaded_by, uploaded_at, description
                        ) VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)
                    ");
                    $attStmt->execute([$payment_id, $doc_name, $file_path, $real_mime, $size, $user_id, $doc_name]);
                }
            }
        }
    }

    // Post to ledger — ONLY for completed payments.
    // When the user selected a specific cash/bank account, post directly to that
    // account (Dr received_into_account / Cr AR) so the money appears in the
    // account's own ledger and balance. Fall back to the static journal_mappings
    // path only when no account was chosen.
    $post_result = ['posted' => false, 'reason' => 'status_not_completed'];
    if ($status === 'completed') {
        $desc           = "Payment {$payment_number} received against Invoice #{$invoice['invoice_number']}";
        $project_id_val = $invoice['project_id'] !== null ? (int)$invoice['project_id'] : null;

        // IN-1 (money.md): post ONE balanced entry into the canonical ledger —
        //   Dr Received-Into (net) [+ Dr WHT Receivable] / Cr Accounts Receivable (gross).
        // AR is resolved via gl_accounts (no dependence on the empty payment_received
        // mapping); idempotent; no current_balance nudge. A payment with no chosen
        // cash/bank account cannot be posted (the account is where the money lands).
        // MONEY-SAFETY (Step 4): the received-into account is mandatory above, so post
        // Dr Received-Into [+WHT] / Cr AR and FAIL LOUDLY — a post failure rolls the
        // whole payment back with the real reason rather than saving money off-book.
        require_once __DIR__ . '/../../core/money_in_posting.php';
        $post_result = postPaymentReceived(
            $pdo, (int)$payment_id, (int)$received_into_account_id, (float)$amount,
            $payment_date, $reference, $desc, $project_id_val, (int)$user_id,
            (float)$wht_amt, $wht_acc ? (int)$wht_acc : null,
            !empty($invoice['warehouse_id']) ? (int)$invoice['warehouse_id'] : null   // the invoice's own warehouse
        );
        if (empty($post_result['posted']) && ($post_result['reason'] ?? '') !== 'already_posted') {
            throw new Exception(depositPostReasonMessage($post_result['reason'] ?? 'unknown'));
        }
    }

    $pdo->commit();

    // BJP's own install: a fully paid subscription invoice extends the customer's company.
    vendorOnInvoicesSettled($pdo, [$invoice_id]);

    // Platform SMS (sms_plan.md C): "payment received" to the customer, when switched on (money actually in only).
    if ($status === 'completed') {
        require_once __DIR__ . '/../../core/sms_events.php';
        smsInvoicePaymentReceived($pdo, (int)$payment_id, (string)$payment_number, (float)$amount, [$invoice_id], (int)$user_id);
    }

    // Bank register — net cash deposited (gross amount minus WHT withheld by customer)
    if ($received_into_account_id && $status === 'completed') {
        $cashIn = round($amount - $wht_amt, 2);
        if ($cashIn > 0) {
            recordBankTransaction($pdo, (int)$received_into_account_id, $cashIn, 'deposit',
                $payment_date, $payment_number,
                "Payment {$payment_number} received for Invoice #{$invoice['invoice_number']}", $user_id);
        }
    }

    // Log activity
    require_once __DIR__ . '/../../helpers.php';
    $log_note = "Recorded Payment: $reference (Amount: " . number_format($amount, 2) . ") for Invoice #$invoice_id";
    if (!empty($post_result['posted'])) {
        $log_note .= " (journal entry #{$post_result['entry_id']})";
    } elseif (($post_result['reason'] ?? '') === 'already_posted') {
        $log_note .= " (already in ledger as entry #{$post_result['existing_entry_id']})";
    }
    logActivity($pdo, $_SESSION['user_id'], $log_note);

    $response = ['success' => true, 'message' => t('Payment recorded successfully'), 'payment_id' => $payment_id];
    if (!empty($post_result['posted'])) {
        $response['journal_entry_id'] = $post_result['entry_id'];
    }
    echo json_encode($response);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error recording payment: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
