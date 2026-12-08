<?php
// File: api/create_product.php
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';
if (isset($_SESSION['user_lang'])) loadLanguage($_SESSION['user_lang']);
require_once __DIR__ . '/../core/stock_ledger.php';
require_once __DIR__ . '/../core/stock_posting.php';
require_once __DIR__ . '/../core/code_generator.php';
global $pdo;

// Check if user is logged in and has permission
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}

$user_id = $_SESSION['user_id'];

// Check permission
if (!isAdmin() && !canEdit('products')) {
    echo json_encode(['success' => false, 'message' => t('Insufficient permissions')]);
    exit();
}

// A request over post_max_size reaches PHP with $_POST and $_FILES empty — always the photo.
if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    echo json_encode(['success' => false, 'message' => sprintf(t('The photo is too large (%s MB). The maximum is 2 MB.'), round((int)$_SERVER['CONTENT_LENGTH'] / 1048576, 1))]);
    exit();
}
if (isset($_FILES['product_image']) && in_array($_FILES['product_image']['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
    echo json_encode(['success' => false, 'message' => t('The photo is too large. The maximum is 2 MB.')]);
    exit();
}

if (!isset($_POST['product_id']) || empty($_POST['product_id'])) {
    echo json_encode(['success' => false, 'message' => t('Product ID is required')]);
    exit();
}

$product_id = intval($_POST['product_id']);

// Phase D — project-scope gate
if (function_exists('assertScopeForRecord')) {
    assertScopeForRecord('products', 'product_id', $product_id);
}

// Selling settings (2026-11-14): in Smart POS a buying price above the selling price is refused
// unless the company allows it (core/price_check.php).
require_once __DIR__ . '/../core/price_check.php';
if ($priceErr = priceBuyingAboveSellingError($pdo, $_POST['cost_price'] ?? null, $_POST['selling_price'] ?? null, (int)($_POST['is_service'] ?? 0) === 1)) {
    echo json_encode(['success' => false, 'message' => $priceErr]);
    exit();
}

try {
    // Start transaction
    $pdo->beginTransaction();

    // Handle file upload
    $image_url = null;
    if (isset($_FILES['product_image']) && $_FILES['product_image']['error'] === UPLOAD_ERR_OK) {
        // Absolute, __DIR__-based save path (DB stores web-relative 'uploads/products/...').
        $upload_dir = __DIR__ . '/../uploads/products/';
        
        // Create directory if it doesn't exist
        if (!file_exists($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }
        
        // Generate unique filename
        $file_extension = pathinfo($_FILES['product_image']['name'], PATHINFO_EXTENSION);
        $unique_filename = uniqid() . '_' . time() . '.' . $file_extension;
        $upload_path = $upload_dir . $unique_filename;
        
        // Validate file type
        $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
        $file_type = mime_content_type($_FILES['product_image']['tmp_name']);
        
        if (!in_array($file_type, $allowed_types)) {
            throw new Exception(t('Invalid file type. Only JPG, PNG, GIF, and WebP images are allowed.'));
        }
        
        // Validate file size (max 2MB)
        if ($_FILES['product_image']['size'] > 2 * 1024 * 1024) {
            throw new Exception(sprintf(t('The photo is too large (%s MB). The maximum is 2 MB.'), round($_FILES['product_image']['size'] / 1048576, 1)));
        }
        
        // Move uploaded file
        assertUploadWithinQuota($pdo, (int)$_FILES['product_image']['size']);
        if (move_uploaded_file($_FILES['product_image']['tmp_name'], $upload_path)) {
            $image_url = 'uploads/products/' . $unique_filename;
            
            // Delete old image if exists
            $old_image_stmt = $pdo->prepare("SELECT image_url FROM products WHERE product_id = ?");
            $old_image_stmt->execute([$product_id]);
            $old_image = $old_image_stmt->fetchColumn();
            if ($old_image && file_exists(__DIR__ . '/../' . $old_image)) {
                unlink(__DIR__ . '/../' . $old_image);
            }
        }
    }
    
    // Get selling price and discount rate first
    $selling_price = floatval($_POST['selling_price']);
    $discount_rate = !empty($_POST['discount_rate']) ? floatval($_POST['discount_rate']) : 0.00;
    
    // Calculate min_selling_price automatically based on discount_rate
    // Formula: Min Selling Price = Selling Price - (Selling Price × Discount Rate / 100)
    $calculated_min_price = $selling_price - ($selling_price * $discount_rate / 100);
    
    // Use calculated value, or manual override if provided
    $min_selling_price = !empty($_POST['min_selling_price']) ? floatval($_POST['min_selling_price']) : $calculated_min_price;
    // Smart POS: no minimum selling price — the minimum is the buying price (core/pos_min_price.php).
    require_once __DIR__ . '/../core/pos_min_price.php';
    $min_selling_price = posMinPriceFor(floatval($_POST['cost_price'] ?? 0), $min_selling_price);
    
    // Combine dimensions
    $dimensions = null;
    if (!empty($_POST['dim_length']) || !empty($_POST['dim_width']) || !empty($_POST['dim_height'])) {
        $l = !empty($_POST['dim_length']) ? $_POST['dim_length'] : '0';
        $w = !empty($_POST['dim_width']) ? $_POST['dim_width'] : '0';
        $h = !empty($_POST['dim_height']) ? $_POST['dim_height'] : '0';
        $dimensions = "{$l}×{$w}×{$h} cm";
    }
    
    // Prepare product data
    $product_data = [
        'product_name' => trim($_POST['product_name']),
        'sku' => !empty($_POST['sku']) ? trim($_POST['sku']) : null,
        'product_code' => !empty($_POST['sku']) ? trim($_POST['sku']) : null,
        'barcode' => !empty($_POST['barcode']) ? trim($_POST['barcode']) : null,
        'description' => !empty($_POST['description']) ? trim($_POST['description']) : null,
        'category_id' => !empty($_POST['category_id']) ? intval($_POST['category_id']) : null,
        'brand_id' => !empty($_POST['brand_id']) ? intval($_POST['brand_id']) : null,
        // supplier_id intentionally NOT in this update set — the "Preferred
        // Supplier" field was removed from the edit form (2026-07-30); any
        // value already stored on existing products is left untouched
        // rather than being silently wiped to NULL on every save.
        'unit' => $_POST['unit'],
        'weight' => !empty($_POST['weight']) ? floatval($_POST['weight']) : 0.000,
        'dimensions' => $dimensions,
        'cost_price' => floatval($_POST['cost_price']),
        'selling_price' => $selling_price,
        'min_selling_price' => $min_selling_price,
        'wholesale_price' => !empty($_POST['wholesale_price']) ? floatval($_POST['wholesale_price']) : 0.00,
        'tax_id' => !empty($_POST['tax_id']) ? intval($_POST['tax_id']) : null,
        'tax_rate' => 0, 
        'discount_rate' => $discount_rate,
        'reorder_level' => !empty($_POST['reorder_level']) ? floatval($_POST['reorder_level']) : 0.000,
        'min_stock_level' => !empty($_POST['min_stock_level']) ? floatval($_POST['min_stock_level']) : 0.000,
        'max_stock_level' => !empty($_POST['max_stock_level']) ? floatval($_POST['max_stock_level']) : 0.000,
        'status' => $_POST['status'] ?? 'active',
        'is_service' => intval($_POST['is_service'] ?? 0),
        // Phase 23 (pos_upgrade_plan.md §8) — combo/bundle products.
        'is_combo' => isset($_POST['is_combo']) ? 1 : 0,
        'is_taxable' => isset($_POST['is_taxable']) ? 1 : 0,
        'track_inventory' => intval($_POST['track_inventory'] ?? 1),
        'manufacturer' => !empty($_POST['manufacturer']) ? trim($_POST['manufacturer']) : null,
        'model' => !empty($_POST['model']) ? trim($_POST['model']) : null,
        'serial_number' => !empty($_POST['serial_number']) ? trim($_POST['serial_number']) : null,
        'warranty_period' => !empty($_POST['warranty_period']) ? intval($_POST['warranty_period']) : 0,
        // Phase 25 (pos_upgrade_plan.md §9) — resolves the pre-existing warranty_period
        // column's day/month/year ambiguity, adds a distinct guarantee concept, and
        // tags the barcode with a symbology for correct print rendering.
        'warranty_unit' => in_array($_POST['warranty_unit'] ?? '', ['days', 'months', 'years'], true) ? $_POST['warranty_unit'] : null,
        'guarantee_period' => !empty($_POST['guarantee_period']) ? intval($_POST['guarantee_period']) : null,
        'guarantee_unit' => in_array($_POST['guarantee_unit'] ?? '', ['days', 'months', 'years'], true) ? $_POST['guarantee_unit'] : null,
        'barcode_symbology' => in_array($_POST['barcode_symbology'] ?? '', ['CODE128', 'CODE39', 'UPC_A', 'UPC_E', 'EAN_8', 'EAN_13'], true) ? $_POST['barcode_symbology'] : 'CODE128',
        // Phase 26 (pos_upgrade_plan.md §9) — gated server-side, never trusted
        // from the client alone: a raw POST can't turn this on for a tenant
        // without the pos_advanced entitlement.
        'track_serials' => (isset($_POST['track_serials']) && canView('pos_advanced')) ? 1 : 0,
        // Phase 30 (pos_upgrade_plan.md §9) — routes this product to a
        // kitchen station for Send-to-Kitchen/KDS; only meaningful behind
        // the restaurant_pos entitlement, gated the same way track_serials
        // is gated behind pos_advanced above.
        'kitchen_station_id' => (!empty($_POST['kitchen_station_id']) && canView('restaurant_pos')) ? intval($_POST['kitchen_station_id']) : null,
        'expiry_days' => !empty($_POST['expiry_days']) ? intval($_POST['expiry_days']) : 0,
        'updated_by' => $user_id,
        'updated_at' => date('Y-m-d H:i:s')
    ];

    if ($image_url) {
        $product_data['image_url'] = $image_url;
    }
    
    // Get tax rate if tax_id is provided
    if ($product_data['tax_id']) {
        $stmt = $pdo->prepare("SELECT rate_percentage FROM tax_rates WHERE rate_id = ?");
        $stmt->execute([$product_data['tax_id']]);
        $tax_rate = $stmt->fetchColumn();
        $product_data['tax_rate'] = $tax_rate ? floatval($tax_rate) : 0;
    }
    
    // Check for duplicate product name — case/space-insensitive so "Water",
    // "water", and "Water " are all treated as the same product.
    if ($product_data['product_name'] !== '') {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE LOWER(TRIM(product_name)) = LOWER(TRIM(?)) AND product_id != ?");
        $stmt->execute([$product_data['product_name'], $product_id]);
        if ($stmt->fetchColumn() > 0) {
            throw new Exception(strtr(t('A product named "{0}" already exists. Please use a different name.'), ['{0}' => $product_data['product_name']]));
        }
    }

    // Check for duplicate SKU — also against product_code, which is UNIQUE and is
    // stored equal to the SKU. A collision on either would otherwise throw an opaque
    // DB error; this gives a clear message instead.
    if ($product_data['sku']) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE (sku = ? OR product_code = ?) AND product_id != ?");
        $stmt->execute([$product_data['sku'], $product_data['sku'], $product_id]);
        if ($stmt->fetchColumn() > 0) {
            throw new Exception(t('SKU already exists on another product.'));
        }
    }
    
    // Check for duplicate barcode
    if ($product_data['barcode']) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE barcode = ? AND product_id != ?");
        $stmt->execute([$product_data['barcode'], $product_id]);
        if ($stmt->fetchColumn() > 0) {
            throw new Exception(t('Barcode already exists on another product.'));
        }
    }
    
    // Update product
    $update_parts = [];
    foreach ($product_data as $key => $value) {
        $update_parts[] = "$key = :$key";
    }
    $update_query = "UPDATE products SET " . implode(', ', $update_parts) . " WHERE product_id = :original_id";

    $product_data['original_id'] = $product_id;
    $stmt = $pdo->prepare($update_query);
    $stmt->execute($product_data);

    // Wholesale price → the Wholesale price group POS charges from. Only when the
    // form actually sent the field (a form without it must not wipe the price);
    // 0 removes the override so POS falls back to the normal price.
    if (array_key_exists('wholesale_price', $_POST)) {
        require_once __DIR__ . '/../core/pos_price_groups.php';
        syncWholesaleGroupPrice($pdo, (int)$product_id, (float)($product_data['wholesale_price'] ?? 0));
    }

    // Handle stock adjustments if provided
    if (isset($_POST['stock']) && is_array($_POST['stock'])) {
        // Same list the edit form renders — a hand-crafted request can't
        // adjust stock in a shop the user was never offered.
        require_once __DIR__ . '/../core/warehouse_scope.php';
        $allowedShopIds = array_map('intval', array_column(warehousesForSelect($pdo), 'warehouse_id'));
        foreach (array_keys($_POST['stock']) as $requestedShopId) {
            if (!in_array((int)$requestedShopId, $allowedShopIds, true)) {
                throw new Exception(t('You do not have access to one of the selected shops.'));
            }
        }
        foreach ($_POST['stock'] as $warehouse_id => $new_quantity) {
            $warehouse_id  = intval($warehouse_id);
            $new_quantity  = floatval($new_quantity);
            if ($new_quantity < 0) continue;

            // Get current stock for this warehouse
            $cur_stmt = $pdo->prepare("SELECT stock_quantity FROM product_stocks WHERE product_id = ? AND warehouse_id = ?");
            $cur_stmt->execute([$product_id, $warehouse_id]);
            $current_qty = floatval($cur_stmt->fetchColumn() ?: 0);

            if ($new_quantity == $current_qty) continue;

            $diff          = $new_quantity - $current_qty;
            $movement_type = $diff > 0 ? 'adjustment_in' : 'adjustment_out';

            // Upsert stock quantity
            $pdo->prepare("
                INSERT INTO product_stocks (product_id, warehouse_id, stock_quantity, reserved_quantity)
                VALUES (?, ?, ?, 0)
                ON DUPLICATE KEY UPDATE stock_quantity = VALUES(stock_quantity)
            ")->execute([$product_id, $warehouse_id, $new_quantity]);

            // Record stock movement
            $reference_number = nextCode($pdo, 'ADJ');
            $movement_id = recordStockMovement($pdo, [
                'product_id'       => $product_id,
                'movement_type'    => $movement_type,
                'quantity'         => abs($diff),
                'unit'             => $product_data['unit'],
                'reference_type'   => 'manual',
                'reference_id'     => $product_id,
                'reference_number' => $reference_number,
                'warehouse_id'     => $warehouse_id,
                'stock_before'     => $current_qty,
                'stock_after'      => $new_quantity,
                'reason'           => 'Stock adjustment via product edit',
                'notes'            => 'Manual stock edit',
                'created_by'       => $user_id,
            ]);

            // GL posting — same call already proven correct in
            // api/create_stock_adjustment.php; this path was silently
            // skipping it (post_principle.md audit).
            // 2026-11-14 — the product's own stock copy and (Smart POS) the shop's batches follow
            // the new count, like a sale or Receive Stock does (core/stock_adjust_sync.php).
            // 2026-11-17 — then the books take exactly the value the batches moved (a reduction is
            // worth the batches it came off, not the product's current buying price).
            require_once __DIR__ . '/../core/stock_adjust_sync.php';
            $sync = stockAdjustAfterChange($pdo, (int)$product_id, $warehouse_id, (float)$product_data['cost_price'], $reference_number);
            $glUnitCost = stockAdjustUnitCostForBooks($sync, $diff, (float)$product_data['cost_price']);
            $pdo->prepare("UPDATE stock_movements SET unit_cost = ?, total_cost = ? WHERE movement_id = ?")
                ->execute([$glUnitCost, round(abs($diff) * $glUnitCost, 2), $movement_id]);

            postStockAdjustmentGl($pdo, $movement_id, $diff, $movement_type,
                $glUnitCost, null, $user_id, date('Y-m-d'), $reference_number);
        }
    }

    // Commit transaction
    $pdo->commit();

    // Log activity
    require_once __DIR__ . '/../helpers.php';
    logActivity($pdo, $user_id, 'Edit product', "User edited product: {$product_data['product_name']}" . ($product_data['sku'] ? " ({$product_data['sku']})" : "") . " (ID $product_id)");
    
    echo json_encode([
        'success' => true,
        'message' => t('Product updated successfully!'),
        'product_id' => $product_id
    ]);
    
} catch (Exception $e) {
    // Rollback transaction on error
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    
    // Delete uploaded file if transaction failed
    if (!empty($image_url) && file_exists('../' . $image_url)) {
        unlink('../' . $image_url);
    }
    
    echo json_encode([
        'success' => false,
        'message' => strtr(t('Error: {0}'), ['{0}' => $e->getMessage()])
    ]);
}