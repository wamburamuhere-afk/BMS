<?php
// scope-audit: skip — product creation API; product catalog is global
// File: api/create_product.php
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';
if (isset($_SESSION['user_lang'])) loadLanguage($_SESSION['user_lang']);
require_once __DIR__ . '/../core/stock_ledger.php';
require_once __DIR__ . '/../core/stock_posting.php';
require_once __DIR__ . '/../core/stock_intake.php';
global $pdo;

// Check if user is logged in and has permission
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}

$user_id = $_SESSION['user_id'];

// Check permission
if (!isAdmin() && !canCreate('products')) {
    echo json_encode(['success' => false, 'message' => t('Insufficient permissions')]);
    exit();
}

// A request over post_max_size reaches PHP with $_POST and $_FILES empty — always the photo.
if (empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    echo json_encode(['success' => false, 'message' => sprintf(t('The photo is too large (%s MB). The maximum is 2 MB.'), round((int)$_SERVER['CONTENT_LENGTH'] / 1048576, 1))]);
    exit();
}
// Over upload_max_filesize: PHP drops the file. Say so instead of saving without the photo.
if (isset($_FILES['product_image']) && in_array($_FILES['product_image']['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
    echo json_encode(['success' => false, 'message' => t('The photo is too large. The maximum is 2 MB.')]);
    exit();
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
    $image_url = '';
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
    
    // Brand "Other (specify)" — resolve 'other' + brand_other into a real brands
    // row, creating it on the fly if it doesn't exist yet (same pattern as the
    // Category "Other" field on the Add Customer form).
    $brand_id = !empty($_POST['brand_id']) ? trim($_POST['brand_id']) : null;
    if ($brand_id === 'other') {
        $brand_other = trim($_POST['brand_other'] ?? '');
        if ($brand_other !== '') {
            $bb = $pdo->prepare("SELECT brand_id FROM brands WHERE LOWER(brand_name) = LOWER(?) AND status = 'active'");
            $bb->execute([$brand_other]);
            $bid = $bb->fetchColumn();
            if ($bid) {
                $brand_id = $bid;
            } else {
                $pdo->prepare("INSERT INTO brands (brand_name, website, description, status) VALUES (?, '', '', 'active')")->execute([$brand_other]);
                $brand_id = $pdo->lastInsertId();
            }
        } else {
            $brand_id = null;
        }
    } else {
        $brand_id = !empty($brand_id) ? intval($brand_id) : null;
    }

    // Category "Other (specify)" — same on-the-fly creation pattern as Brand above.
    $category_id = !empty($_POST['category_id']) ? trim($_POST['category_id']) : null;
    if ($category_id === 'other') {
        $category_other = trim($_POST['category_other'] ?? '');
        if ($category_other !== '') {
            $cc = $pdo->prepare("SELECT category_id FROM categories WHERE LOWER(category_name) = LOWER(?) AND status = 'active' AND type = 'product'");
            $cc->execute([$category_other]);
            $cid = $cc->fetchColumn();
            if ($cid) {
                $category_id = $cid;
            } else {
                $pdo->prepare("INSERT INTO categories (category_name, type, status) VALUES (?, 'product', 'active')")->execute([$category_other]);
                $category_id = $pdo->lastInsertId();
            }
        } else {
            $category_id = null;
        }
    } else {
        $category_id = !empty($category_id) ? intval($category_id) : null;
    }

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
        'category_id' => $category_id,
        'brand_id' => $brand_id,
        // supplier_id intentionally omitted — the "Preferred Supplier" field
        // was removed from the add-product form (2026-07-30, same as update_product.php);
        // new-tenant schemas do not carry this column so including it crashes the INSERT.
        'unit' => $_POST['unit'],
        'weight' => !empty($_POST['weight']) ? floatval($_POST['weight']) : 0.000,
        'dimensions' => $dimensions,
        'cost_price' => floatval($_POST['cost_price']),
        'selling_price' => $selling_price,
        'min_selling_price' => $min_selling_price,
        'wholesale_price' => !empty($_POST['wholesale_price']) ? floatval($_POST['wholesale_price']) : 0.00,
        'tax_id' => !empty($_POST['tax_id']) ? intval($_POST['tax_id']) : null,
        'tax_rate' => 0, // Will be updated if tax_id is provided
        'discount_rate' => $discount_rate,
        'reorder_level' => !empty($_POST['reorder_level']) ? floatval($_POST['reorder_level']) : 0.000,
        'min_stock_level' => !empty($_POST['min_stock_level']) ? floatval($_POST['min_stock_level']) : 0.000,
        'max_stock_level' => !empty($_POST['max_stock_level']) ? floatval($_POST['max_stock_level']) : 0.000,
        'image_url' => $image_url,
        'status' => $_POST['status'] ?? 'active',
        'is_service' => intval($_POST['is_service'] ?? 0),
        'is_taxable' => isset($_POST['is_taxable']) ? 1 : 0,
        'track_inventory' => intval($_POST['track_inventory'] ?? 1),
        'manufacturer' => !empty($_POST['manufacturer']) ? trim($_POST['manufacturer']) : null,
        'model' => !empty($_POST['model']) ? trim($_POST['model']) : null,
        'serial_number' => !empty($_POST['serial_number']) ? trim($_POST['serial_number']) : null,
        'warranty_period' => !empty($_POST['warranty_period']) ? intval($_POST['warranty_period']) : 0,
        // Phase 25 (pos_upgrade_plan.md §9) — see api/update_product.php for context.
        'warranty_unit' => in_array($_POST['warranty_unit'] ?? '', ['days', 'months', 'years'], true) ? $_POST['warranty_unit'] : null,
        'guarantee_period' => !empty($_POST['guarantee_period']) ? intval($_POST['guarantee_period']) : null,
        'guarantee_unit' => in_array($_POST['guarantee_unit'] ?? '', ['days', 'months', 'years'], true) ? $_POST['guarantee_unit'] : null,
        'barcode_symbology' => in_array($_POST['barcode_symbology'] ?? '', ['CODE128', 'CODE39', 'UPC_A', 'UPC_E', 'EAN_8', 'EAN_13'], true) ? $_POST['barcode_symbology'] : 'CODE128',
        // Phase 26 (pos_upgrade_plan.md §9) — see api/update_product.php for context.
        'track_serials' => (isset($_POST['track_serials']) && canView('pos_advanced')) ? 1 : 0,
        // Phase 30 (pos_upgrade_plan.md §9) — see api/update_product.php for context.
        'kitchen_station_id' => (!empty($_POST['kitchen_station_id']) && canView('restaurant_pos')) ? intval($_POST['kitchen_station_id']) : null,
        'expiry_days' => !empty($_POST['expiry_days']) ? intval($_POST['expiry_days']) : 0,
        'created_by' => $user_id
    ];
    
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
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE LOWER(TRIM(product_name)) = LOWER(TRIM(?))");
        $stmt->execute([$product_data['product_name']]);
        if ($stmt->fetchColumn() > 0) {
            throw new Exception(strtr(t('A product named "{0}" already exists. Please use a different name.'), ['{0}' => $product_data['product_name']]));
        }
    }

    // Check for duplicate SKU — also against product_code, which is UNIQUE and is
    // stored equal to the SKU. A collision on either would otherwise throw an opaque
    // DB error; this gives a clear message instead.
    if ($product_data['sku']) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE sku = ? OR product_code = ?");
        $stmt->execute([$product_data['sku'], $product_data['sku']]);
        if ($stmt->fetchColumn() > 0) {
            throw new Exception(t('SKU already exists. Please use a different SKU.'));
        }
    }
    
    // Check for duplicate barcode
    if ($product_data['barcode']) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE barcode = ?");
        $stmt->execute([$product_data['barcode']]);
        if ($stmt->fetchColumn() > 0) {
            throw new Exception(t('Barcode already exists. Please use a different barcode.'));
        }
    }
    
    // Insert product
    $columns = implode(', ', array_keys($product_data));
    $placeholders = ':' . implode(', :', array_keys($product_data));
    
    $stmt = $pdo->prepare("INSERT INTO products ($columns) VALUES ($placeholders)");
    $stmt->execute($product_data);
    
    $product_id = $pdo->lastInsertId();

    // Wholesale price → the Wholesale price group POS charges from (it never reads
    // products.wholesale_price), same as Receive Stock does. Inside the transaction.
    if ((float)($product_data['wholesale_price'] ?? 0) > 0) {
        require_once __DIR__ . '/../core/pos_price_groups.php';
        syncWholesaleGroupPrice($pdo, (int)$product_id, (float)$product_data['wholesale_price']);
    }

    // Handle initial stock if provided
    $initial_stock = null;
    if (isset($_POST['initial_stock_data'])) {
        $initial_stock = json_decode($_POST['initial_stock_data'], true);
    } elseif (isset($_POST['initial_stock']) && is_array($_POST['initial_stock'])) {
        $initial_stock = $_POST['initial_stock'];
    }

    // Manufacturing/Expiry dates for the opening batch (products_simple_pos_plan.md
    // §2/§4) — one date pair for the product's very first stock, same as a single
    // GRN line. Optional: not every product expires.
    $initial_mfg_date = !empty($_POST['manufacturing_date']) ? $_POST['manufacturing_date'] : null;
    $initial_expiry_date = !empty($_POST['expiry_date']) ? $_POST['expiry_date'] : null;

    if ($initial_stock) {
        // Same list the form renders, so a hand-crafted request can't stock a
        // shop the user was never offered.
        require_once __DIR__ . '/../core/warehouse_scope.php';
        $allowedShopIds = array_map('intval', array_column(warehousesForSelect($pdo), 'warehouse_id'));
        foreach ($initial_stock as $warehouse_id => $quantity) {
            if ((float)$quantity > 0 && !in_array((int)$warehouse_id, $allowedShopIds, true)) {
                throw new Exception(t('You do not have access to one of the selected shops.'));
            }
        }
        foreach ($initial_stock as $warehouse_id => $quantity) {
            if ($quantity > 0) {
                // Every stock intake becomes a real, trackable batch — the same
                // helper the POS Restock flow and GRN approval already use — so a
                // product's very first stock is never invisible to the batch/
                // expiry system (products_simple_pos_plan.md §1-2).
                $intake = receiveProductBatch($pdo, [
                    'product_id'         => $product_id,
                    'warehouse_id'       => $warehouse_id,
                    'quantity'           => $quantity,
                    'unit_cost'          => (float)$product_data['cost_price'],
                    'write_batch'        => true,
                    'expiry_date'        => $initial_expiry_date,
                    'manufacturing_date' => $initial_mfg_date,
                    'selling_price'      => $product_data['selling_price'] ?? null,
                    'wholesale_price'    => $product_data['wholesale_price'] ?? null,
                    'movement_type'      => 'adjustment_in',
                    'reference_type'     => 'manual',
                    'reference_id'       => $product_id,
                    'reference_number'   => $product_data['sku'] ?? null,
                    'movement_date'      => date('Y-m-d'),
                    'created_by'         => $user_id,
                    'notes'              => 'Initial product stock',
                ]);
                $movement_id = $intake['movement_id'];

                // GL posting: Dr Inventory / Cr Opening Balance (take-on equity) —
                // same pattern as manual stock adjustments (core/stock_posting.php).
                postStockAdjustmentGl(
                    $pdo,
                    $movement_id,
                    (float)$quantity,
                    'adjustment_in',
                    (float)$product_data['cost_price'],
                    null,
                    $user_id,
                    date('Y-m-d'),
                    $product_data['sku'] ?? ('PROD-' . $product_id)
                );
            }
        }
    }
    
    // Commit transaction
    $pdo->commit();

    // Log activity
    require_once __DIR__ . '/../helpers.php';
    logActivity($pdo, $user_id, 'Create product', "User created a new product: {$product_data['product_name']}" . ($product_data['sku'] ? " ({$product_data['sku']})" : "") . " (ID $product_id)");
    
    echo json_encode([
        'success' => true,
        'message' => t('Product created successfully!'),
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