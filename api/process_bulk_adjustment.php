<?php
// scope-audit: skip — bulk stock adjustment; project-specific adjustment scope deferred to Phase G-2
/**
 * API: Process Bulk Stock Adjustment
 * Processes CSV file and performs bulk stock adjustments.
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/stock_posting.php';
require_once __DIR__ . '/../core/warehouse_scope.php';

// Suppress errors to ensure only clean JSON is returned
error_reporting(0);
ini_set('display_errors', 0);

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}

if (!canCreate('stock_adjustments')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: you do not have permission to process bulk stock adjustments')]);
    exit();
}

$user_id = $_SESSION['user_id'];
$default_type = $_POST['default_type'] ?? 'adjustment_in';
$default_reason = $_POST['default_reason'] ?? 'Bulk adjustment';
$default_warehouse = intval($_POST['default_warehouse'] ?? 0);

try {
    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        throw new Exception(t('File upload failed'));
    }

    $file = $_FILES['file']['tmp_name'];
    $handle = fopen($file, 'r');
    
    // Skip BOM if present
    $bom = fread($handle, 3);
    if ($bom != "\xEF\xBB\xBF") {
        rewind($handle);
    }
    
    $headers = fgetcsv($handle, escape: '\\');
    if (!$headers) {
        throw new Exception(t('Empty or invalid CSV file'));
    }
    
    // Normalize headers
    $headers = array_map('trim', array_map('strtolower', $headers));
    
    $processed = 0;
    $success_count = 0;
    $failed_count = 0;
    $errors = [];

    while (($row = fgetcsv($handle, escape: '\\')) !== false) {
        if (empty(array_filter($row))) continue; // Skip empty rows
        
        $processed++;
        $data = array_combine($headers, $row);
        
        $sku = trim($data['sku'] ?? '');
        $quantity = floatval($data['quantity'] ?? 0);
        $movement_type = trim($data['movement_type'] ?? $default_type);
        $reason = trim($data['reason'] ?? $default_reason);
        $warehouse_id = intval($data['warehouse_id'] ?? $default_warehouse);
        $unit_cost_input = isset($data['unit_cost']) ? floatval($data['unit_cost']) : 0;
        $notes = trim($data['notes'] ?? '');

        if (empty($sku)) {
            $failed_count++;
            $errors[] = strtr(t('Row {0}: Missing SKU'), ['{0}' => $processed]);
            continue;
        }

        if ($warehouse_id <= 0) {
            $failed_count++;
            $errors[] = strtr(t('Row {0}: Invalid {1} ID for SKU {2}'), ['{0}' => $processed, '{1}' => ((isShopLabel()?"Shop":"Warehouse")), '{2}' => $sku]);
            continue;
        }

        if (!userCan('warehouse', $warehouse_id)) {
            $failed_count++;
            $errors[] = strtr(t('Row {0}: Access denied — warehouse {1} is not in your assigned scope (SKU {2})'), ['{0}' => $processed, '{1}' => $warehouse_id, '{2}' => $sku]);
            continue;
        }

        try {
            $pdo->beginTransaction();

            // Get product details
            $stmt = $pdo->prepare("SELECT product_id, product_name, unit, cost_price FROM products WHERE sku = ? OR barcode = ?");
            $stmt->execute([$sku, $sku]);
            $product = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$product) {
                throw new Exception(strtr(t('Product not found for SKU: {0}'), ['{0}' => $sku]));
            }

            $product_id = $product['product_id'];

            // Get current stock
            $stmt = $pdo->prepare("
                SELECT COALESCE(stock_quantity, 0) as stock_quantity,
                       COALESCE(reserved_quantity, 0) as reserved_quantity
                FROM product_stocks 
                WHERE product_id = ? AND warehouse_id = ?
            ");
            $stmt->execute([$product_id, $warehouse_id]);
            $stock_data = $stmt->fetch(PDO::FETCH_ASSOC);

            $current_stock = $stock_data ? $stock_data['stock_quantity'] : 0;
            $reserved_stock = $stock_data ? $stock_data['reserved_quantity'] : 0;

            // Calculate new stock
            if (in_array($movement_type, ['adjustment_in', 'found'])) {
                $new_stock = $current_stock + $quantity;
                $adj_quantity = $quantity;
            } else {
                $new_stock = $current_stock - $quantity;
                $adj_quantity = -$quantity;
            }

            $unit_cost = $unit_cost_input > 0 ? $unit_cost_input : floatval($product['cost_price']);
            require_once __DIR__ . '/../core/code_generator.php';
            $reference_number = nextCode($pdo, 'BULK');

            // Insert stock movement
            $stmt = $pdo->prepare("
                INSERT INTO stock_movements (
                    product_id, movement_type, quantity, unit, unit_cost, total_cost,
                    reference_type, reference_number, warehouse_id,
                    stock_before, stock_after, reason, notes, created_by
                ) VALUES (?, ?, ?, ?, ?, ?, 'manual', ?, ?, ?, ?, ?, ?, ?)
            ");

            $stmt->execute([
                $product_id, $movement_type, abs($quantity), $product['unit'], $unit_cost, abs($quantity) * (float)$unit_cost,
                $reference_number, $warehouse_id, $current_stock, $new_stock,
                $reason, $notes, $user_id
            ]);
            $movement_id = (int)$pdo->lastInsertId();

            // Update product_stocks
            $stmt = $pdo->prepare("
                INSERT INTO product_stocks (product_id, warehouse_id, stock_quantity, reserved_quantity)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE stock_quantity = VALUES(stock_quantity)
            ");
            $stmt->execute([$product_id, $warehouse_id, $new_stock, $reserved_stock]);

            // Sync aggregate products table
            $stmt = $pdo->prepare("
                UPDATE products p
                SET p.stock_quantity = (SELECT COALESCE(SUM(stock_quantity), 0) FROM product_stocks WHERE product_id = p.product_id),
                    p.current_stock = (SELECT COALESCE(SUM(stock_quantity), 0) FROM product_stocks WHERE product_id = p.product_id)
                WHERE p.product_id = ?
            ");
            $stmt->execute([$product_id]);

            // 2026-11-14 — Smart POS: the shop's batches follow the new count (core/stock_adjust_sync.php).
            require_once __DIR__ . '/../core/stock_adjust_sync.php';
            $sync = stockAdjustReconcileBatches($pdo, (int)$product_id, (int)$warehouse_id, (float)$unit_cost, $reference_number);

            // GL posting — same call already proven correct in
            // api/create_stock_adjustment.php; this path was silently
            // skipping it entirely (post_principle.md audit).
            // 2026-11-17 — moved after the batch sync so the books take exactly the value the batches moved.
            $glUnitCost = stockAdjustUnitCostForBooks($sync, (float)$adj_quantity, (float)$unit_cost);
            if (abs($glUnitCost - (float)$unit_cost) > 0.00005) {
                $pdo->prepare("UPDATE stock_movements SET unit_cost = ?, total_cost = ? WHERE movement_id = ?")
                    ->execute([$glUnitCost, round(abs((float)$quantity) * $glUnitCost, 2), $movement_id]);
            }
            postStockAdjustmentGl($pdo, $movement_id, $adj_quantity, $movement_type,
                $glUnitCost, null, $user_id, date('Y-m-d'), $reference_number);

            $pdo->commit();
            $success_count++;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $failed_count++;
            $errors[] = "Row $processed ($sku): " . $e->getMessage();
        }
    }

    fclose($handle);

    // Activity Log
    if ($success_count > 0) {
        logActivity($pdo, $user_id, "Bulk Stock Adjustment", "Processed $processed rows, $success_count successful, $failed_count failed");
    }

    echo json_encode([
        'success' => true,
        'processed' => $processed,
        'success_count' => $success_count,
        'failed_count' => $failed_count,
        'errors' => $errors,
        'message' => t('Bulk processing finished.')
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
