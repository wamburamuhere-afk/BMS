<?php
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../helpers/transaction_helper.php';
require_once __DIR__ . '/../../core/payment_source.php';
require_once __DIR__ . '/../../core/bank_register.php';
require_once __DIR__ . '/../../core/expense_posting.php';
require_once __DIR__ . '/../../core/gl_accounts.php';
require_once __DIR__ . '/../../core/pos_nav.php';

header('Content-Type: application/json');

try {
    // Check if user is authenticated
    if (!isAuthenticated()) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }

    if (!canCreate('expenses')) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => t('Access Denied: you do not have permission to create expenses')]);
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => t('Method not allowed')]);
        exit;
    }

    // Validate required fields
    $required_fields = ['expense_date', 'amount', 'description']; // Removed expense_account_id from strict requirement
    foreach ($required_fields as $field) {
        if (empty($_POST[$field])) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => strtr(t('Missing required field: {0}'), ['{0}' => $field])]);
            exit;
        }
    }

    // Simple POS mode (expenses_simple_pos_plan.md): the Add Expense form hides
    // the Expense Type, Account, and "Paid From" fields entirely, so they never
    // arrive in $_POST for a simple-mode tenant — auto-resolve them instead of
    // erroring. Real double-entry posting below is unchanged either way.
    $simplePos = posSimpleModeEnabled();

    // Sanitize and prepare data
    $expense_date       = $_POST['expense_date'];
    $expense_account_id = !empty($_POST['expense_account_id']) ? intval($_POST['expense_account_id']) : null;

    // Fallback: no account chosen (always the case in Simple POS; also covers
    // the normal form when nothing was picked) — the canonical catch-all
    // expense account, not just whichever one sorts first alphabetically.
    if (!$expense_account_id) {
        $expense_account_id = miscExpenseAccountId($pdo);
        if (!$expense_account_id) {
            throw new Exception(t('No valid Expense Account found in the system. Please create one in the Chart of Accounts.'));
        }
    }
    $type_id            = !empty($_POST['expense_type']) ? intval($_POST['expense_type']) : null;
    $category_id        = !empty($_POST['category_id']) ? intval($_POST['category_id']) : null;
    $amount             = floatval($_POST['amount']);
    $bank_account_id    = !empty($_POST['bank_account_id']) ? intval($_POST['bank_account_id']) : null;
    $project_id         = !empty($_POST['project_id']) ? intval($_POST['project_id']) : null;
    // Shop (warehouse) this expense belongs to — Simple POS only (the field is
    // only rendered on that form; a normal-mode expense stays company-wide,
    // warehouse_id NULL, same as project_id above). Feeds the Simple Mode
    // dashboard chart's per-shop expense line — see core/pos_dashboard_metrics.php.
    $warehouse_id       = !empty($_POST['warehouse_id']) ? intval($_POST['warehouse_id']) : null;

    // Every expense must name the cash/bank account it is paid from, so the
    // money actually leaves that account (consistent with all other payments).
    // Simple POS hides this field — auto-resolve the tenant's cash account
    // instead of asking; the normal form still requires an explicit choice.
    if (!$bank_account_id && $simplePos) {
        $bank_account_id = defaultCashAccountId($pdo);
        // Restaurant focus (2026-11-02): a restaurant-only company pays from the same cash account its sales and purchases use.
        require_once __DIR__ . '/../../core/restaurant_scope.php';
        if (restaurantOnlyCompany($pdo)) {
            require_once __DIR__ . '/../../core/sales_posting.php';
            $bank_account_id = posReceiptAccountId($pdo, 'cash') ?: $bank_account_id;
        }
    }
    if (!$bank_account_id) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $simplePos
            ? 'No cash/bank account is configured for this business yet. Please set one up first.'
            : t('Please choose the account the expense is paid from (Paid From).')]);
        exit;
    }

    // Phase C — when project_id is supplied, it must be in user scope.
    if ($project_id && !userCan('project', $project_id)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => t('Access denied: this project is not in your scope.')]);
        exit;
    }

    // Same discipline for warehouse_id — a hand-crafted request can't post an
    // expense against a shop outside the user's scope.
    if ($warehouse_id && !userCan('warehouse', $warehouse_id)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => t('Access denied: this warehouse is not in your scope.')]);
        exit;
    }

    $description        = trim($_POST['description']);
    $notes              = isset($_POST['notes']) ? trim($_POST['notes']) : null;
    // Simple POS's Add Expense form has no status field at all — it's a
    // single-step "I spent money" entry, not the multi-step Reviewed ->
    // Approved -> Paid workflow the full form exposes. Default it to 'paid'
    // instead of 'pending' so it actually counts as recognized spend right
    // away (feeds the Simple Mode dashboard chart's expense line — see
    // core/pos_dashboard_metrics.php). Safe because Simple POS always has a
    // real bank_account_id by this point (auto-resolved above), so the
    // 'paid' validation below passes the same way it already does for Quick
    // Expense. Normal mode is untouched — still defaults to 'pending'.
    $requested_status = trim($_POST['status'] ?? ($simplePos ? 'paid' : 'pending'));
    $status = ($requested_status === 'paid'
               && $bank_account_id > 0
               && $expense_account_id > 0
               && $amount > 0)
        ? 'paid'
        : 'pending';
    $budget_id          = !empty($_POST['budget_id']) ? intval($_POST['budget_id']) : null;
    $voucher_id         = !empty($_POST['voucher_id']) ? intval($_POST['voucher_id']) : null;
    $created_by         = getCurrentUserId();
    $expense_items      = isset($_POST['expense_items']) ? $_POST['expense_items'] : null;

    // Paid To Logic — unified paid_to_id from form. 'other' (Simple POS "More")
    // is a manually-typed payee with no Staff/Supplier record at all.
    $paid_to_type = !empty($_POST['paid_to_type']) ? $_POST['paid_to_type'] : null;
    $paid_to_id   = !empty($_POST['paid_to_id']) ? intval($_POST['paid_to_id']) : null;
    $payee_manual_role = null;
    $payee_manual_name = null;
    if ($paid_to_type === 'other') {
        $paid_to_id        = null;
        $payee_manual_role = trim($_POST['payee_manual_role'] ?? '');
        $payee_manual_name = trim($_POST['payee_manual_name'] ?? '');
        if ($payee_manual_role === '' || $payee_manual_name === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => t('Please enter who this expense was paid to (both role and name).')]);
            exit;
        }
    }
    $invoice_id   = !empty($_POST['invoice_id']) ? intval($_POST['invoice_id']) : null;
    $payroll_id   = !empty($_POST['payroll_id']) ? intval($_POST['payroll_id']) : null;

    // Start database transaction
    $pdo->beginTransaction();

    // Insert into database
    $sql = "INSERT INTO expenses (
        expense_date, expense_account_id, type_id, amount, bank_account_id,
        project_id, warehouse_id, budget_id, voucher_id, description, notes, status,
        created_by, paid_to_type, paid_to_id, payee_manual_role, payee_manual_name,
        invoice_id, payroll_id, expense_items
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";

    $stmt = $pdo->prepare($sql);
    $result = $stmt->execute([
        $expense_date, $expense_account_id, $type_id, $amount, $bank_account_id,
        $project_id, $warehouse_id, $budget_id, $voucher_id, $description, $notes, $status,
        $created_by, $paid_to_type, $paid_to_id, $payee_manual_role, $payee_manual_name,
        $invoice_id, $payroll_id, $expense_items
    ]);

    if ($result) {
        $expense_id = $pdo->lastInsertId();

        // Insert Category into mapping table
        if ($category_id) {
            $pdo->prepare("INSERT INTO expense_category_map (expense_id, category_id) VALUES (?, ?)")
                ->execute([$expense_id, $category_id]);
        }

        // GAP 1 (pending path) still holds: create defers the posting for pending expenses.
        // Direct-pay path: when status=paid is requested (e.g. Quick Expense), post the
        // SAME two-step accrual-then-settle sequence as the manual pending→approved→paid
        // flow (update_expense_status.php) instead of a single Dr Expense / Cr Bank leg —
        // so P&L recognition (the accrual entry) always lands on expense_date regardless
        // of which path an expense was entered through. Falls back to the old direct
        // posting only if the Accrued Expenses account isn't configured.
        if ($status === 'paid') {
            $ref  = 'EXP-' . $expense_id;
            $desc = 'Expense #' . $expense_id . ': ' . substr($description, 0, 100);

            // The expense's shop goes onto both entries so the per-shop Profit
            // Report sees it (NULL = company-wide).
            $accr = postExpenseAccrual($pdo, (int)$expense_id, $expense_account_id, $amount,
                $expense_date, $project_id, (int)$created_by, $ref, $description, $warehouse_id);

            $settle_debit = $expense_account_id;
            if (!empty($accr['posted'])) {
                $accruedAcc = accruedExpensesAccountId($pdo);
                if ($accruedAcc) $settle_debit = (int)$accruedAcc;
            }

            $txnId = postOutflow(
                $pdo,
                'expense',
                $bank_account_id, // Cr — cash/bank account (money leaves here)
                $settle_debit,    // Dr — Accrued Expenses (settling the accrual) or Expense (fallback)
                $amount,
                $expense_date,
                $ref,
                $desc,
                $project_id,
                0,    // no WHT on Quick Expense
                null,
                $warehouse_id
            );

            if (!$txnId) {
                throw new Exception(t('Ledger posting failed — verify the expense account and paid-from account are active.'));
            }

            $pdo->prepare("UPDATE expenses SET transaction_id = ? WHERE expense_id = ?")
                ->execute([$txnId, $expense_id]);

            recordBankTransaction(
                $pdo,
                $bank_account_id,
                $amount,
                'withdrawal',
                $expense_date,
                $ref,
                $desc,
                $created_by
            );
        }

        logActivity($pdo, $created_by, 'Create expense', "User created a new expense: $description (ID $expense_id)");

        $pdo->commit();

        // Smart-notification: a new expense needs review. Fail-safe + kill-switched.
        require_once __DIR__ . '/../../core/notify.php';
        dispatchEvent($pdo, 'expense.needs_review', [
            'entity_type' => 'expense',
            'entity_id'   => (int)$expense_id,
            'project_id'  => $project_id !== null ? (int)$project_id : null,
            'title'       => 'Expense awaiting review: ' . substr((string)$description, 0, 80),
            'message'     => strtr(t('A new expense ({0}) has been created and needs review.'), ['{0}' => (number_format((float)$amount,2))]),
            'action_url'  => 'expenses/view?id=' . (int)$expense_id,
        ]);

        // Build ledger summary for the success notification.
        // Fetch both account labels (code — name) in one query.
        $ledger = null;
        if ($status === 'paid') {
            $accLookup = $pdo->prepare(
                "SELECT account_id, CONCAT(COALESCE(NULLIF(account_code,''),'?'), ' — ', account_name) AS label
                   FROM accounts WHERE account_id IN (?, ?)"
            );
            $accLookup->execute([$settle_debit, $bank_account_id]);
            $accMap = [];
            foreach ($accLookup->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $accMap[(int)$row['account_id']] = $row['label'];
            }
            $ledger = [
                'dr' => $accMap[$settle_debit]    ?? t('Expense Account'),
                'cr' => $accMap[$bank_account_id] ?? 'Bank/Cash Account',
                'amount' => number_format($amount, 2),
            ];
        }

        echo json_encode([
            'success' => true,
            'message' => t('Expense saved successfully.'),
            'id'      => $expense_id,
            'posted'  => ($status === 'paid'),
            'ledger'  => $ledger,
        ]);
    } else {
        throw new Exception(t('Failed to insert expense'));
    }

} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log("Database error in add_expense.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => strtr(t('Database error: {0}'), ['{0}' => $e->getMessage()])]);
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log("Error in add_expense.php: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => strtr(t('Server error: {0}'), ['{0}' => $e->getMessage()])]);
}
?>
