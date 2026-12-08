<?php
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../helpers.php';

header('Content-Type: application/json');

if (!canCreate('purchase_returns')) {
    echo json_encode(['success' => false, 'message' => t('Permission denied')]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => t('Invalid request method')]);
    exit;
}

try {
    // Start transaction
    $pdo->beginTransaction();

    // Get input data
    $supplierId        = $_POST['supplier_id'] ?? null;
    $warehouseId       = !empty($_POST['warehouse_id'])        ? intval($_POST['warehouse_id'])        : null;
    $receiptId         = !empty($_POST['receipt_id'])          ? intval($_POST['receipt_id'])          : null;
    $supplierInvoiceId = !empty($_POST['supplier_invoice_id']) ? intval($_POST['supplier_invoice_id']) : null;
    $returnDate        = $_POST['return_date'] ?? date('Y-m-d');
    $reason = $_POST['reason'] ?? '';
    $reasonDetails = $_POST['reason_details'] ?? '';
    $notes = $_POST['notes'] ?? '';
    $items = $_POST['items'] ?? [];

    if (empty($supplierId) || empty($returnDate) || empty($items)) {
        throw new Exception(t('Please fill in all required fields and add at least one item.'));
    }

    // Phase E — project-scope gate via linked GRN when provided
    if (!empty($receiptId) && function_exists('assertScopeForRecord')) {
        assertScopeForRecord('purchase_receipts', 'receipt_id', (int)$receiptId);
    }

    // Calculate totals with per-item VAT (BMS standard: 0% or 18%)
    $subtotal    = 0;
    $totalTax    = 0;
    foreach ($items as $item) {
        $qty   = floatval($item['quantity'] ?? 0);
        $price = floatval($item['unit_price'] ?? 0);
        if (!empty($item['name']) && $qty > 0) {
            $raw_rate  = floatval($item['tax_rate'] ?? 0);
            $tax_rate  = ($raw_rate == 18) ? 18 : 0;
            $line_base = $qty * $price;
            $line_tax  = $line_base * ($tax_rate / 100);
            $subtotal += $line_base;
            $totalTax += $line_tax;
        }
    }
    $totalAmount = $subtotal + $totalTax;

    // Generate specific return number
    // Format: RET-YYYYMMDD-XXXX
    $prefix = 'RET-' . date('Ymd') . '-';
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM purchase_returns WHERE return_number LIKE ?");
    $stmt->execute([$prefix . '%']);
    $count = $stmt->fetchColumn();
    $returnNumber = $prefix . str_pad($count + 1, 4, '0', STR_PAD_LEFT);

    // Handle optional file attachment
    $attachmentPath = null;
    if (!empty($_FILES['attachment']['name'])) {
        $uploadDir = __DIR__ . '/../uploads/procurement/purchase_returns/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        $allowed = ['pdf','jpg','jpeg','png'];
        $ext = strtolower(pathinfo($_FILES['attachment']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed)) throw new Exception(t('Invalid file type. Only PDF, JPG, PNG allowed.'));
        if ($_FILES['attachment']['size'] > 10 * 1024 * 1024) throw new Exception(t('File too large. Max 10MB.'));
        $filename = 'RET_' . time() . '_' . uniqid() . '.' . $ext;
        assertUploadWithinQuota($pdo, (int)$_FILES['attachment']['size']);
        if (!move_uploaded_file($_FILES['attachment']['tmp_name'], $uploadDir . $filename)) {
            throw new Exception(t('Failed to upload attachment.'));
        }
        $attachmentPath = 'uploads/procurement/purchase_returns/' . $filename;
    }

    // Insert Return Record
    $stmt = $pdo->prepare("
        INSERT INTO purchase_returns (
            warehouse_id, supplier_id, receipt_id, supplier_invoice_id, return_number, return_date,
            status, reason, reason_details, notes, total_amount, total_tax, grand_total, created_by
        ) VALUES (
            ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?, ?, ?
        )
    ");

    $userId = $_SESSION['user_id'] ?? 0;
    $stmt->execute([
        $warehouseId, $supplierId, $receiptId, $supplierInvoiceId, $returnNumber, $returnDate,
        $reason, $reasonDetails, $notes, $subtotal, $totalTax, $totalAmount, $userId
    ]);
    
    $returnId = $pdo->lastInsertId();

    // ── e-signature capture (Created By) ─ returns three-approval slice
    if (!function_exists('workflowCaptureSignature')) {
        require_once __DIR__ . '/../core/workflow.php';
    }
    $wfActor = workflowActorSnapshot();
    workflowCaptureSignature(
        $pdo, 'purchase_return', (int)$returnId, 'created',
        (int)$userId, $wfActor['name'], $wfActor['role']
    );

    // Insert Items
    $itemStmt = $pdo->prepare("
        INSERT INTO purchase_return_items (
            purchase_return_id, original_invoice_item_id, product_id, product_name,
            quantity, unit_price, tax_rate, tax_amount, line_total, reason
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
        )
    ");

    foreach ($items as $item) {
        $productId         = !empty($item['product_id']) ? intval($item['product_id']) : null;
        $productName       = $item['name'] ?? '';
        $quantity          = floatval($item['quantity'] ?? 0);
        $unitPrice         = floatval($item['unit_price'] ?? 0);
        $itemReason        = $item['item_reason'] ?? '';
        $origInvItemId     = !empty($item['original_invoice_item_id']) ? intval($item['original_invoice_item_id']) : null;
        $raw_rate          = floatval($item['tax_rate'] ?? 0);
        $tax_rate          = ($raw_rate == 18) ? 18 : 0;
        $line_base         = $quantity * $unitPrice;
        $line_tax          = $line_base * ($tax_rate / 100);
        $lineTotal         = $line_base + $line_tax;

        if (empty($productName) || $quantity <= 0) {
            continue;
        }

        // Server-side available-qty guard when invoice item is linked
        if ($origInvItemId) {
            $stmtMax = $pdo->prepare("
                SELECT
                    sii.quantity AS original_qty,
                    COALESCE((
                        SELECT SUM(pri.quantity)
                        FROM purchase_return_items pri
                        JOIN purchase_returns pr ON pri.purchase_return_id = pr.purchase_return_id
                        WHERE pri.original_invoice_item_id = sii.item_id
                          AND pr.status NOT IN ('rejected','cancelled')
                    ), 0) AS already_returned
                FROM supplier_invoice_items sii
                WHERE sii.item_id = ?
            ");
            $stmtMax->execute([$origInvItemId]);
            $row = $stmtMax->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $maxRet = max(0, floatval($row['original_qty']) - floatval($row['already_returned']));
                if ($quantity > $maxRet) {
                    throw new Exception(strtr(t('Return qty for \'{0}\' ({1}) exceeds max returnable ({2}).'), ['{0}' => $productName, '{1}' => $quantity, '{2}' => $maxRet]));
                }
            }
        }

        // Validate warehouse stock
        if ($productId && $warehouseId) {
            $stmtCheck = $pdo->prepare("SELECT stock_quantity FROM product_stocks WHERE product_id = ? AND warehouse_id = ?");
            $stmtCheck->execute([$productId, $warehouseId]);
            $available = $stmtCheck->fetchColumn() ?: 0;
            if (floatval($available) < $quantity) {
                throw new Exception(strtr(t('Insufficient stock for \'{0}\'. Required: {1}, Available: {2}.'), ['{0}' => $productName, '{1}' => $quantity, '{2}' => $available]));
            }
        }

        $itemStmt->execute([
            $returnId, $origInvItemId, $productId, $productName,
            $quantity, $unitPrice, $tax_rate, $line_tax, $lineTotal, $itemReason
        ]);
    }

    $pdo->commit();

    logActivity($pdo, $userId, "Created Purchase Return", "Return: $returnNumber (ID: $returnId), Supplier ID: $supplierId, Total: $totalAmount");

    // Smart-notification: a new purchase return needs attention. Fail-safe + kill-switched.
    require_once __DIR__ . '/../core/notify.php';
    dispatchEvent($pdo, 'purchase_return.pending', [
        'entity_type' => 'purchase_return',
        'entity_id'   => (int)$returnId,
        'title'       => 'Purchase return pending: ' . $returnNumber,
        'message'     => strtr(t('A new purchase return {0} has been created and needs attention.'), ['{0}' => $returnNumber]),
        'action_url'  => 'purchase_return_view?id=' . (int)$returnId,
    ]);

    echo json_encode(['success' => true, 'message' => t('Purchase return created successfully')]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode(['success' => false, 'message' => strtr(t('Error: {0}'), ['{0}' => $e->getMessage()])]);
}
?>
