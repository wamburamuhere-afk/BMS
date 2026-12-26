<?php
require_once __DIR__ . '/../../roots.php';

header('Content-Type: application/json');

if (!isAuthenticated()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

try {
    $voucher_id_check = isset($_POST['id']) ? intval($_POST['id']) : 0;
    if ($voucher_id_check > 0 ? !canEdit('payment_vouchers') : !canCreate('payment_vouchers')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => strtr(t('Access Denied: you do not have permission to {0} payment vouchers'), ['{0}' => (($voucher_id_check>0?'edit':'create'))])]);
        exit();
    }

    // Lazy migration for expense_id and attachment if missing
    $existing_cols = $pdo->query("SHOW COLUMNS FROM payment_vouchers")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('expense_id', $existing_cols)) {
        try { $pdo->exec("ALTER TABLE payment_vouchers ADD COLUMN expense_id INT NULL DEFAULT NULL AFTER project_id"); } catch (PDOException $e) {}
    }
    if (!in_array('attachment', $existing_cols)) {
        try { $pdo->exec("ALTER TABLE payment_vouchers ADD COLUMN attachment VARCHAR(255) NULL DEFAULT NULL AFTER reference_number"); } catch (PDOException $e) {}
    }

    $voucher_id = isset($_POST['id']) ? intval($_POST['id']) : 0;

    // Phase C — scope checks:
    //  - When editing, block updates against vouchers on projects not in user scope.
    //  - When creating, the incoming project_id must be in user scope.
    if ($voucher_id > 0) {
        assertScopeForRecord('payment_vouchers', 'id', $voucher_id);
    }
    if (!empty($_POST['project_id']) && !userCan('project', (int)$_POST['project_id'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => t('Access denied: this project is not in your scope.')]);
        exit();
    }

    $payee_name = trim($_POST['payee_name'] ?? '');
    $amount = floatval($_POST['amount'] ?? 0);
    $date = $_POST['date'] ?? date('Y-m-d');
    $description = trim($_POST['description'] ?? '');
    $payment_method = $_POST['payment_method'] ?? 'cash';
    $reference = trim($_POST['reference'] ?? '');
    $category_id = isset($_POST['category_id']) && !empty($_POST['category_id']) ? intval($_POST['category_id']) : null;
    // The voucher "category" is now a real EXPENSE ACCOUNT (Dr expense / Cr paid-from on pay).
    $expense_account_id = !empty($_POST['expense_account_id']) ? intval($_POST['expense_account_id']) : null;
    $project_id = !empty($_POST['project_id']) ? intval($_POST['project_id']) : null;
    $expense_id = !empty($_POST['expense_id']) ? intval($_POST['expense_id']) : null;
    $amount_in_words = trim($_POST['amount_in_words'] ?? '');
    
    if (empty($payee_name) || $amount <= 0) {
        throw new Exception(t('Payee Name and valid Amount are required.'));
    }

    // Handle File Upload
    $attachment_path = $_POST['existing_attachment'] ?? null;
    if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] == 0) {
        // Written path and STORED path must come from the same pair — see
        // core/tenant_bootstrap.php. Unprefixed on the legacy install.
        require_once __DIR__ . '/../../core/tenant_bootstrap.php';
        $upload_dir = bmsUploadsDir('finance/vouchers');   // creates dir + .htaccess guard
        $file_ext = strtolower(pathinfo($_FILES['attachment']['name'], PATHINFO_EXTENSION));
        $file_name = 'pv_' . bin2hex(random_bytes(12)) . '.' . $file_ext;
        assertUploadWithinQuota($pdo, (int)$_FILES['attachment']['size']);
        if (move_uploaded_file($_FILES['attachment']['tmp_name'], $upload_dir . $file_name)) {
            $attachment_path = bmsUploadsRel('finance/vouchers') . $file_name;
            registerFileInLibrary($pdo, $attachment_path, $_FILES['attachment']['name'], $_FILES['attachment']['size'], 'Payment Voucher Attachment', 'voucher,finance', $_SESSION['user_id']);
        }
    }

    if ($voucher_id > 0) {
        // Ledger lock — only a pending voucher may be edited; once approved/paid
        // (posted) it is finalised. Corrections go through void/reverse.
        require_once __DIR__ . '/../../core/code_generator.php';
        $pvStatusStmt = $pdo->prepare("SELECT status FROM payment_vouchers WHERE id = ?");
        $pvStatusStmt->execute([$voucher_id]);
        $pvCurStatus = (string)$pvStatusStmt->fetchColumn();
        if (documentGlPosted($pdo, 'payment_voucher', $voucher_id) || in_array($pvCurStatus, ['paid', 'approved', 'cancelled'], true)) {
            http_response_code(409);
            echo json_encode(['success' => false, 'message' => t('This payment voucher is finalised/posted and locked. Void or reverse it to make changes.')]);
            exit();
        }

        // Re-code (legacy/stale number) + body update commit together — a
        // partial failure can't leave a re-coded number on stale voucher data.
        $pdo->beginTransaction();
        try {
            $curPv = $pdo->prepare("SELECT voucher_number FROM payment_vouchers WHERE id = ?");
            $curPv->execute([$voucher_id]);
            $oldPv = (string)$curPv->fetchColumn();
            $newPv = codeForEdit($pdo, 'PV', $oldPv, 'PV-[0-9].*', 'payment_vouchers', (int)$voucher_id);
            if ($newPv !== $oldPv) {
                $pdo->prepare("UPDATE payment_vouchers SET voucher_number = ? WHERE id = ?")->execute([$newPv, $voucher_id]);
            }

            // Update
            $stmt = $pdo->prepare("
                UPDATE payment_vouchers
                SET vouch_date=?, payee_name=?, amount=?, amount_in_words=?, description=?,
                    payment_method=?, reference_number=?, expense_category_id=?, expense_account_id=?,
                    needs_review=0, project_id=?, expense_id=?, attachment=?
                WHERE id=?
            ");
            $stmt->execute([
                $date, $payee_name, $amount, $amount_in_words, $description,
                $payment_method, $reference, $category_id, $expense_account_id, $project_id,
                $expense_id, $attachment_path, $voucher_id
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $message = t('Voucher updated successfully');
    } else {
        // Number allocation + INSERT commit together so a failed save can't
        // burn a sequential voucher number.
        require_once __DIR__ . '/../../core/code_generator.php';
        $pdo->beginTransaction();
        try {
            // Company-prefixed sequential voucher number (BFS-PV-0001), gap-free.
            $voucher_number = nextCode($pdo, 'PV');

            // Insert
            $stmt = $pdo->prepare("
                INSERT INTO payment_vouchers
                (voucher_number, vouch_date, payee_name, amount, amount_in_words, description,
                 payment_method, reference_number, expense_category_id, expense_account_id, project_id,
                 expense_id, attachment, prepared_by, status, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', NOW())
            ");
            $stmt->execute([
                $voucher_number, $date, $payee_name, $amount, $amount_in_words, $description,
                $payment_method, $reference, $category_id, $expense_account_id, $project_id,
                $expense_id, $attachment_path, $_SESSION['user_id']
            ]);
            $voucher_id = $pdo->lastInsertId();

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $message = strtr(t('Voucher created successfully ({0})'), ['{0}' => $voucher_number]);
    }

    // If linked to an expense, check if it's fully paid
    if ($expense_id) {
        $sum_stmt = $pdo->prepare("SELECT SUM(amount) FROM payment_vouchers WHERE expense_id = ? AND status IN ('approved', 'paid')");
        $sum_stmt->execute([$expense_id]);
        $total_paid = $sum_stmt->fetchColumn() ?: 0;

        $exp_stmt = $pdo->prepare("SELECT amount FROM expenses WHERE expense_id = ?");
        $exp_stmt->execute([$expense_id]);
        $exp_amount = $exp_stmt->fetchColumn() ?: 0;

        // Optionally update expense status if logic allows
        // if ($total_paid >= $exp_amount) {
        //    $pdo->prepare("UPDATE expenses SET status='paid' WHERE expense_id=?")->execute([$expense_id]);
        // }
    }

    // Phase 3a — payment-voucher writes are high-sensitivity financial events.
    $isUpdate = ($_POST['voucher_id'] ?? 0) > 0;
    if ($isUpdate) {
        logActivity($pdo, $_SESSION['user_id'] ?? 0, 'Edit payment voucher', "User edited payment voucher: $payee_name (ID $voucher_id)");
    } else {
        logActivity($pdo, $_SESSION['user_id'] ?? 0, 'Create payment voucher', "User created a new payment voucher: $payee_name (ID $voucher_id)");
    }

    // Smart-notification: a new payment voucher needs approval. Fail-safe + kill-switched.
    if (!$isUpdate) {
        require_once __DIR__ . '/../../core/notify.php';
        dispatchEvent($pdo, 'voucher.needs_approval', [
            'entity_type' => 'payment_voucher',
            'entity_id'   => (int)$voucher_id,
            'project_id'  => !empty($project_id) ? (int)$project_id : null,
            'title'       => 'Payment voucher to approve: ' . ($voucher_number ?? ''),
            'message'     => strtr(t('A new payment voucher for {0} ({1}) needs approval.'), ['{0}' => safe_output($payee_name), '{1}' => (number_format((float)$amount,2))]),
            'action_url'  => 'payment_vouchers',
        ]);
    }

    echo json_encode(['success' => true, 'message' => $message, 'id' => $voucher_id]);

} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
