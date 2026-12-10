<?php
// Phase 6 (pos_upgrade_plan.md) — warehouse_id is now checked against the
// requesting user's own warehouse scope before any stock is touched.
/**
 * API: Process POS Sale
 * Complete sale transaction with inventory update
 */
header('Content-Type: application/json');
require_once __DIR__ . '/../../roots.php';
// Respect the caller's saved language preference (set by header.php on their
// last page load) so t()-wrapped messages below come back in the right
// language, not always English.
if (isset($_SESSION['user_lang'])) {
    loadLanguage($_SESSION['user_lang']);
}

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../helpers.php';
require_once __DIR__ . '/../../core/stock_ledger.php';
require_once __DIR__ . '/../../core/warehouse_scope.php';
require_once __DIR__ . '/../../core/pos_override_guard.php';
require_once __DIR__ . '/../../core/pos_price_groups.php';
require_once __DIR__ . '/../../core/pos_batch_consumption.php';
require_once __DIR__ . '/../../core/pos_line_cost.php';
require_once __DIR__ . '/../../core/pos_serial_tracking.php';
require_once __DIR__ . '/../../core/pos_unit_conversion.php';
require_once __DIR__ . '/../../core/pos_quantity.php';
require_once __DIR__ . '/../../core/pos_credit_limit.php';
require_once __DIR__ . '/../../core/code_generator.php';
require_once __DIR__ . '/../../core/mobile_auth.php';
require_once __DIR__ . '/../../core/service_plans.php';
require_once __DIR__ . '/../../core/pos_old_sales.php';
mobileBearerAuth();

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => t('Unauthorized')]);
    exit();
}

if (!canCreate('pos')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => wLabel('Access Denied: you do not have permission to process POS sales', 'Access Denied: you do not have permission to sell')]);
    exit();
}

try {
    global $pdo;

    // Ensure pos_sales.due_date exists before opening the transaction — MySQL
    // DDL triggers an implicit commit, so this must stay outside beginTransaction().
    // Self-heals tenants that haven't run the 2026_09_16_pos_sales_due_date migration.
    try {
        if (!$pdo->query("SHOW COLUMNS FROM pos_sales LIKE 'due_date'")->fetch()) {
            $pdo->exec("ALTER TABLE pos_sales ADD COLUMN due_date DATE NULL AFTER payment_date");
            try { $pdo->exec("ALTER TABLE pos_sales ADD INDEX idx_pos_sales_due_date (due_date)"); } catch (PDOException $_ddlE) {}
        }
    } catch (PDOException $_ddlE) {}
    // Self-heal offline-sync columns — DDL must stay outside the transaction.
    try {
        if (!$pdo->query("SHOW COLUMNS FROM pos_sales LIKE 'client_uuid'")->fetch()) {
            $pdo->exec("ALTER TABLE pos_sales ADD COLUMN client_uuid VARCHAR(36) NULL AFTER shift_id");
            try { $pdo->exec("ALTER TABLE pos_sales ADD UNIQUE KEY ux_pos_sales_client_uuid (client_uuid)"); } catch (PDOException $_ddlE) {}
        }
    } catch (PDOException $_ddlE) {}
    try {
        if (!$pdo->query("SHOW COLUMNS FROM pos_sales LIKE 'sold_at'")->fetch()) {
            $pdo->exec("ALTER TABLE pos_sales ADD COLUMN sold_at DATETIME NULL AFTER client_uuid");
        }
    } catch (PDOException $_ddlE) {}

    // Read body once here — php://input is a one-shot stream.
    $_posRawBody    = file_get_contents('php://input');
    $_posEarlyInput = json_decode($_posRawBody, true) ?: [];

    // Self-heal the "Record Old Sale" flags (migration 2026_10_27_pos_record_old_sale)
    // for a tenant that hasn't run it yet — DDL must stay outside the transaction.
    if (!empty($_posEarlyInput['old_sale'])) {
        try {
            if (!$pdo->query("SHOW COLUMNS FROM pos_sales LIKE 'is_past_entry'")->fetch()) {
                $pdo->exec("ALTER TABLE pos_sales ADD COLUMN is_past_entry TINYINT(1) NOT NULL DEFAULT 0");
            }
            if (!$pdo->query("SHOW COLUMNS FROM cash_register_shifts LIKE 'is_past_entry'")->fetch()) {
                $pdo->exec("ALTER TABLE cash_register_shifts ADD COLUMN is_past_entry TINYINT(1) NOT NULL DEFAULT 0");
            }
        } catch (PDOException $_ddlE) {}
    }

    // Idempotency pre-check (read-only, outside the transaction).
    // If this client_uuid is already committed, return the original result immediately
    // so the Flutter app can safely retry over flaky connections without creating duplicates.
    $_preClientUuid = '';
    if (!empty($_posEarlyInput['client_uuid'])) {
        $uuid = trim((string)$_posEarlyInput['client_uuid']);
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid)) {
            $_preClientUuid = $uuid;
            try {
                $dupChk = $pdo->prepare("SELECT sale_id, receipt_number, payment_status FROM pos_sales WHERE client_uuid = ? LIMIT 1");
                $dupChk->execute([$_preClientUuid]);
                if ($dup = $dupChk->fetch(PDO::FETCH_ASSOC)) {
                    echo json_encode([
                        'success'        => true,
                        'idempotent'     => true,
                        'message'        => t('Sale already recorded.'),
                        'sale_id'        => (int)$dup['sale_id'],
                        'receipt_number' => $dup['receipt_number'],
                        'payment_status' => $dup['payment_status'],
                    ]);
                    exit;
                }
            } catch (PDOException $_idemp) {
                // Column not yet on this tenant (self-heal may have failed) — proceed normally.
                $_preClientUuid = '';
            }
        }
    }

    $pdo->beginTransaction();

    // Re-use the body already read above.
    $input = $_posEarlyInput;
    if (empty($input)) {
        throw new Exception(t("Invalid input data"), 422);
    }

    $user_id = $_SESSION['user_id'];
    // Nullable INT columns: the POS frontend sends '' (empty string) for the
    // "General/All Warehouses", "No Project" and "Walk-in" options. The old
    // "?? null" only caught a MISSING key, so '' was bound straight into the INT
    // columns — fine on a non-strict local MySQL (coerced to 0) but rejected by a
    // strict-mode server with "Incorrect integer value: '' for column ...".
    // Coerce empty/blank to a real NULL so sales work under STRICT_TRANS_TABLES.
    $toNullableInt = function ($v) {
        return ($v === null || $v === '' || $v === false) ? null : (int)$v;
    };
    $customer_id  = $toNullableInt($input['customer_id']  ?? null);
    $warehouse_id = $toNullableInt($input['warehouse_id'] ?? null);
    $project_id   = $toNullableInt($input['project_id']   ?? null);
    // Phase 14 (pos_upgrade_plan.md §8) — selling price tiers. 0/absent = no
    // group chosen, every line resolves to plain products.selling_price,
    // identical to pre-Phase-14 behaviour.
    $price_group_id = $toNullableInt($input['price_group_id'] ?? null) ?? 0;
    $payment_method = $input['payment_method'] ?? 'cash';
    $amount_tendered = floatval($input['amount_tendered'] ?? 0);
    $items = $input['items'] ?? [];
    $subtotal = floatval($input['subtotal'] ?? 0);
    $discount_percentage = floatval($input['discount_percentage'] ?? 0);
    $discount_amount = floatval($input['discount_amount'] ?? 0);
    $tax = floatval($input['tax'] ?? 0);
    $total = floatval($input['total'] ?? 0);
    // Server-side receipt numbers use an atomic daily sequence (code_sequences table)
    // so concurrent sales never collide. Client-supplied numbers (offline POS) are
    // accepted as-is; idempotency is handled above via client_uuid.
    // A platform subscription extends the company only through a paid invoice (service_plans_plan.md Phase 6).
    if (is_array($items) && ($mapped = spPlatformMappedNames($pdo, array_column(array_filter($items, 'is_array'), 'product_id')))) {
        throw new Exception(strtr(t('"{0}" is a system subscription. Sell this through an invoice so the company\'s subscription is extended.'), ['{0}' => reset($mapped)]), 422);
    }
    // Allocated below, once the sale's own date is known (an old sale numbers on its day).
    $receipt_number = $input['receipt_number'] ?? null;
    $split_details = $input['split_details'] ?? null;

    // pos_credit_receivables_plan.md Phase 1 — Simple POS credit sales only
    // (pos.php's due-date popup); undefined for every other sale, and even
    // for a credit sale it's optional here — the client is what enforces
    // "required" for Simple POS, this endpoint just accepts a real date or
    // stores null, exactly like every other pre-existing caller.
    $due_date = null;
    if (!empty($input['due_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$input['due_date'])) {
        $due_date = $input['due_date'];
    }
    // Offline-sync: idempotency key (validated above) + client-supplied sale timestamp.
    $client_uuid     = $_preClientUuid; // '' when not provided or format invalid
    $sold_at         = date('Y-m-d H:i:s'); // default to server NOW; overridden below if client provides a valid timestamp
    $sale_date_value = date('Y-m-d H:i:s'); // pos_sales.sale_date is DATETIME — always store full timestamp
    if (!empty($input['sold_at'])) {
        $ts = strtotime((string)$input['sold_at']);
        // Accept timestamps up to 30 days in the past and 5 minutes in the future
        // (tolerance for clock drift). Falls back to server time silently.
        if ($ts && $ts >= time() - 2592000 && $ts <= time() + 300) {
            $sold_at         = date('Y-m-d H:i:s', $ts);
            $sale_date_value = date('Y-m-d H:i:s', $ts);
        }
    }

    // Record Old Sale (core/pos_old_sales.php): a sale made on an earlier day,
    // typed in now from the POS. Its own date and time decide the receipt number,
    // the shift it lands in, and the date of its stock, ledger and bank entries.
    $is_old_sale = !empty($input['old_sale']);
    if ($is_old_sale) {
        if (!canView('pos_past_sales')) {
            throw new Exception(t('You do not have permission to record old sales.'), 403);
        }
        $old_at = trim((string)($input['sold_at'] ?? ''));
        if ($old_err = posOldSaleTimeError($old_at)) {
            throw new Exception($old_err, 422);
        }
        $sold_at = $sale_date_value = date('Y-m-d H:i:s', strtotime($old_at));
        $receipt_number = null;   // never the terminal's own today-dated number
    }
    // The day every entry of this sale is dated: today for a normal sale, the
    // sale's own day for an old sale or an offline sale synced later.
    $effective_date = substr($sale_date_value, 0, 10);
    if ($receipt_number === null) {
        $receipt_number = nextReceiptNumber($pdo, $effective_date === date('Y-m-d') ? '' : date('Ymd', strtotime($effective_date)));
    }

    // Phase 30 (pos_upgrade_plan.md §9) — Restaurant module. All three fields
    // are optional and additive: a plain retail sale that never sends them
    // behaves byte-for-byte as before. table_id is verified below (must
    // belong to $warehouse_id) before being trusted for the post-commit
    // status flip.
    $table_id = $toNullableInt($input['table_id'] ?? null);
    // restaurant_plan.md Phase 4 — split bill: paying PART of a table's order keeps the table and
    // its open order (the till saves the remaining items back to it right after).
    $keep_table = $table_id && !empty($input['keep_table']);
    $sale_type_in = in_array($input['sale_type'] ?? '', ['walk_in', 'customer', 'online', 'delivery', 'dine_in', 'take_away'], true)
        ? $input['sale_type'] : 'walk_in';
    $assigned_to = $toNullableInt($input['assigned_to'] ?? null);

    // Phase 8 (pos_upgrade_plan.md §7) — persist the true per-tender breakdown of a
    // split sale so shift-close reconciliation (close_shift.php) and any future
    // Z-report can read it back accurately (previously nothing recorded which
    // portion went to which tender). Only split sales need this column — a
    // non-split sale's tender is already fully described by payment_method +
    // grand_total, so it stays NULL.
    require_once __DIR__ . '/../../core/pos_shift_reporting.php';
    $payment_details_json = ($payment_method === 'split' && is_array($split_details))
        ? buildSplitPaymentLegs($split_details)
        : null;

    // Payment model — how much is actually collected NOW vs put on the customer's
    // account (credit). For non-credit methods the sale is paid in full; for
    // 'credit' the cashier may take a deposit (amount_paid) or nothing. The
    // authoritative payment_status / balance is finalised after the server
    // recomputes the total (see below).
    $is_credit = ($payment_method === 'credit');
    // When the client sends amount_tendered but omits amount_paid (Flutter pattern),
    // use tendered — the non-credit guard below then fires on underpayment.
    $amount_paid_now = isset($input['amount_paid'])
        ? floatval($input['amount_paid'])
        : ($is_credit ? 0.0 : ($amount_tendered > 0 ? $amount_tendered : $total));
    if ($amount_paid_now < 0) $amount_paid_now = 0.0;
    if ($is_credit && empty($customer_id)) {
        throw new Exception(t('Credit sales require a customer — you cannot sell on credit to a walk-in.'), 422);
    }
    // 2026-11-17 — how the part paid now on a credit sale came in (cash / mobile money / bank /
    // card). Drives the payment record, the account it is booked to, the bank register and the
    // cash drawer. Absent (older app builds) = cash, exactly as before.
    $deposit_method = 'cash';
    if ($is_credit) {
        $dm = (string)($input['deposit_method'] ?? 'cash');
        $deposit_method = in_array($dm, ['cash', 'mobile_money', 'bank_transfer', 'card'], true) ? $dm : 'cash';
    }
    // The method the money actually received is booked under: the sale's own method, or for a
    // credit sale the deposit's method.
    $receipt_method = $is_credit ? $deposit_method : $payment_method;

    if (empty($items)) {
        throw new Exception(t("No items in cart"), 422);
    }

    // Warehouse is compulsory — a sale must be drawn from a specific warehouse.
    if (empty($warehouse_id)) {
        throw new Exception(t("A warehouse must be selected for the sale."), 422);
    }
    if (!userCan('warehouse', $warehouse_id)) {
        throw new Exception(isShopLabel(true) ? t("Access denied: this shop is not in your assigned scope.") : t("Access denied: this warehouse is not in your assigned scope."), 403);
    }

    // Phase 30 — a table_id must genuinely belong to the sale's own
    // warehouse; never trust it bare from the client (a stale/forged
    // table_id from a different warehouse must not flip a stranger's table).
    if ($table_id) {
        $tblChk = $pdo->prepare("SELECT 1 FROM restaurant_tables WHERE table_id = ? AND warehouse_id = ?");
        $tblChk->execute([$table_id, $warehouse_id]);
        if (!$tblChk->fetchColumn()) {
            throw new Exception(wLabel('The selected table does not belong to this warehouse.', 'The selected table does not belong to this shop.', true), 422);
        }
        // restaurant_order_flow_plan.md — the kitchen and the bill agree before the sale is written:
        // dishes sent to the kitchen but no longer on a full bill are cancelled (cooked food needs the
        // cashier + a reason in the team flow), and in the team flow every dish paid for must have been
        // served (a payer who also works the kitchen may confirm "mark all served": kitchen_served_ok).
        require_once __DIR__ . '/../../core/restaurant_order_flow.php';
        if (!$is_old_sale && restaurantShopActive($pdo, (int)$warehouse_id)) {
            rofGuardBill($pdo, [
                'warehouse_id' => (int)$warehouse_id, 'table_id' => (int)$table_id, 'items' => $items,
                'keep_table' => $keep_table, 'user_id' => (int)$user_id,
                'served_ok' => !empty($input['kitchen_served_ok']), 'reason' => trim((string)($input['cancel_reason'] ?? '')),
            ]);
        }
    }

    // Check for active shift — pos_sales.shift_id is NOT NULL, so this must be
    // validated before the insert, not silently passed through as null.
    if ($is_old_sale) {
        // The cashier's own shift that covered that time, or a closed
        // back-dated one for that day — never today's shift by default.
        $shift = posOldSaleResolveShift($pdo, (int)$user_id, $sale_date_value, $warehouse_id, null);
    } else {
        $stmt = $pdo->prepare("SELECT shift_id, register_id, warehouse_id FROM cash_register_shifts WHERE user_id = ? AND status = 'active' LIMIT 1");
        $stmt->execute([$user_id]);
        $shift = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    $shift_id = $shift['shift_id'] ?? null;
    if (!$shift_id) {
        throw new Exception(t("Please start a cash register shift before completing a sale."), 409);
    }

    // Shop scope (2026-09-16): a shift opened on a shop-assigned register is
    // locked to that one shop (pos.php disables the Warehouse dropdown for the
    // duration) — enforce it here too, since userCan('warehouse', ...) above
    // only proves the CASHIER may see that warehouse, not that it's the one
    // THIS shift is actually staffing. Without this, a cashier granted several
    // shops (or a supervisor) could still sell against a different shop than
    // the till they signed into, defeating the whole point of the lock. A
    // shift on a still-unassigned ("legacy") register has no such constraint.
    if (!empty($shift['warehouse_id']) && (int)$shift['warehouse_id'] !== (int)$warehouse_id) {
        throw new Exception(wLabel('This sale\'s warehouse does not match the warehouse your current shift is locked to.', 'This sale\'s shop does not match the shop your current shift is locked to.', true), 409);
    }

    // Phase 8 (pos_upgrade_plan.md §7) — denormalise the register onto the sale
    // itself (pos_sales.register_id/register_name already existed on this schema
    // but were never populated, always sitting at the column default). Stamping
    // it at sale time — rather than deriving it later via a join through
    // shift_id — matches how customer_name is already denormalised alongside
    // customer_id, and keeps a sale's register a fixed fact of the sale even if
    // the shift row is later touched for any reason.
    $register_id = (int)($shift['register_id'] ?? 1);
    $regNameStmt = $pdo->prepare("SELECT register_name FROM pos_registers WHERE register_id = ?");
    $regNameStmt->execute([$register_id]);
    $register_name = $regNameStmt->fetchColumn() ?: null;

    // pos_sales.payment_method is a DB enum that does NOT include 'split' (it has
    // 'mixed' for exactly this case) — inserting the frontend's raw 'split' value
    // was silently coerced to '' by MySQL's non-strict enum handling (confirmed
    // live: one pre-existing sale row already has payment_method=''). Store the
    // real enum value while keeping $payment_method ('split') for the branching
    // logic below, which mirrors the frontend's own naming.
    $db_payment_method = ($payment_method === 'split') ? 'mixed' : $payment_method;

    // Insert sale
    $change = $input['change_given'] ?? ($amount_tendered - $total);

    // Defensive: a tenant whose database hasn't yet had the Phase 30
    // migration applied (pos_sales.assigned_to/table_id missing) must never
    // be unable to sell at all over it — retry without those two columns
    // rather than letting the whole sale fail. Both are Phase 30-only
    // metadata (waiter assignment / dine-in table); omitting them for an
    // un-migrated tenant is identical to how this endpoint behaved before
    // that phase shipped.
    try {
        $stmt = $pdo->prepare("
            INSERT INTO pos_sales (
                client_uuid, sold_at,
                receipt_number, shift_id, user_id, assigned_to, customer_id, warehouse_id, table_id, project_id,
                subtotal, discount_percentage, discount_amount, tax_amount, grand_total,
                payment_method, amount_tendered, change_given, payment_details, register_id, register_name,
                sale_type, sale_status, payment_status, due_date, sale_date, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'completed', 'pending', ?, ?, NOW())
        ");
        $stmt->execute([
            $client_uuid ?: null, $sold_at,
            $receipt_number, $shift_id, $user_id, $assigned_to, $customer_id, $warehouse_id, $table_id, $project_id,
            $subtotal, $discount_percentage, $discount_amount, $tax, $total,
            $db_payment_method, $amount_tendered, $change, $payment_details_json, $register_id, $register_name,
            $sale_type_in, $due_date, $sale_date_value
        ]);
    } catch (PDOException $e) {
        // Concurrent duplicate on client_uuid: two retries hit the server simultaneously.
        // The first committed; return its data as success (same as the pre-check path).
        if ($client_uuid !== '' && str_contains($e->getMessage(), 'Duplicate') &&
            (str_contains($e->getMessage(), 'client_uuid') || str_contains($e->getMessage(), 'ux_pos_sales_client_uuid'))) {
            $pdo->rollBack();
            $concDup = null;
            try {
                $cDupChk = $pdo->prepare("SELECT sale_id, receipt_number, payment_status FROM pos_sales WHERE client_uuid = ? LIMIT 1");
                $cDupChk->execute([$client_uuid]);
                $concDup = $cDupChk->fetch(PDO::FETCH_ASSOC);
            } catch (PDOException $_e) {}
            echo json_encode([
                'success'        => true,
                'idempotent'     => true,
                'message'        => t('Sale already recorded.'),
                'sale_id'        => $concDup ? (int)$concDup['sale_id'] : 0,
                'receipt_number' => $concDup['receipt_number'] ?? '',
                'payment_status' => $concDup['payment_status'] ?? '',
            ]);
            exit;
        }
        $missingAssignedTable = stripos($e->getMessage(), 'assigned_to') !== false || stripos($e->getMessage(), "'table_id'") !== false;
        $missingDueDate = stripos($e->getMessage(), "'due_date'") !== false;
        if (!$missingAssignedTable && !$missingDueDate) {
            throw $e; // a real, unrelated DB error — let the outer catch roll back normally
        }
        if ($missingDueDate) {
            error_log('process_sale.php: pos_sales.due_date missing (tenant DB likely missing the 2026_09_16_pos_sales_due_date migration) — retrying without it.');
        }
        if ($missingAssignedTable) {
            error_log('process_sale.php: pos_sales.assigned_to/table_id missing (tenant DB likely missing the Phase 30 migration) — retrying without them: ' . $e->getMessage());
        }
        $stmt = $pdo->prepare("
            INSERT INTO pos_sales (
                client_uuid, sold_at,
                receipt_number, shift_id, user_id, customer_id, warehouse_id, project_id,
                subtotal, discount_percentage, discount_amount, tax_amount, grand_total,
                payment_method, amount_tendered, change_given, payment_details, register_id, register_name,
                sale_type, sale_status, payment_status, due_date, sale_date, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'completed', 'pending', ?, ?, NOW())
        ");
        $stmt->execute([
            $client_uuid ?: null, $sold_at,
            $receipt_number, $shift_id, $user_id, $customer_id, $warehouse_id, $project_id,
            $subtotal, $discount_percentage, $discount_amount, $tax, $total,
            $db_payment_method, $amount_tendered, $change, $payment_details_json, $register_id, $register_name,
            $sale_type_in, $due_date, $sale_date_value
        ]);
    }

    $sale_id = $pdo->lastInsertId();
    
    // Insert sale items and update inventory
    // Recalculate totals server-side for security
    $calculated_subtotal = 0;
    $calculated_discount = 0;
    $calculated_tax = 0;
    $calculated_total = 0;
    
    // Build project stock subquery for validation
    $product_ids = array_column($items, 'product_id');
    $placeholders = str_repeat('?,', count($product_ids) - 1) . '?';
    
    $project_stock_subquery = "0";
    if ($project_id > 0) {
        $project_stock_subquery = "(SELECT COALESCE(SUM(CASE WHEN movement_type = 'in' THEN quantity ELSE -quantity END), 0) 
                                    FROM stock_movements sm 
                                    WHERE sm.product_id = p.product_id 
                                    AND sm.project_id = ? " . ($warehouse_id ? "AND sm.warehouse_id = ?" : "") . ")";
    }

    $fetchStmt = $pdo->prepare("
        SELECT p.product_id, p.product_name, p.selling_price, p.min_selling_price, p.is_service, p.is_combo, p.track_serials, p.unit,
               COALESCE(SUM(ps.stock_quantity - IFNULL(ps.reserved_quantity, 0)), 0) as general_available,
               $project_stock_subquery as project_available,
               COALESCE(SUM(IFNULL(ps.reserved_quantity, 0)), 0) as current_warehouse_reserved
        FROM products p
        LEFT JOIN product_stocks ps ON p.product_id = ps.product_id " . ($warehouse_id ? "AND ps.warehouse_id = ?" : "") . "
        WHERE p.product_id IN ($placeholders)
        GROUP BY p.product_id
    ");

    $fetchParams = [];
    if ($project_id > 0) {
        $fetchParams[] = $project_id;
        if ($warehouse_id) $fetchParams[] = $warehouse_id;
    }
    if ($warehouse_id) $fetchParams[] = $warehouse_id;
    foreach ($product_ids as $id) $fetchParams[] = $id;

    $fetchStmt->execute($fetchParams);
    $products_db = $fetchStmt->fetchAll(PDO::FETCH_ASSOC);
    $products_map = array_column($products_db, null, 'product_id');

    // Phase 25 (pos_upgrade_plan.md §9) — snapshot each product's plain catalog
    // selling_price BEFORE any price-group/promo override is merged in below,
    // so the printed receipt's "was" price (for lines with an active promo)
    // reflects the real list price, not a price-group tier — the two concepts
    // are deliberately not conflated in the cosmetic strikethrough.
    $catalogSellingPrices = [];
    foreach ($products_map as $pid => $p) {
        $catalogSellingPrices[$pid] = (float)$p['selling_price'];
    }
    $activePromoProductIds = array_keys(resolveActivePromoPrices($pdo, $product_ids));

    // Phase 14 (pos_upgrade_plan.md §8) — resolve each product's authoritative
    // price for the chosen price group BEFORE the item loop below, so
    // core/pos_override_guard.php::resolvePosLineBasePrice() (which reads
    // $db_product['selling_price']) is automatically group-aware without
    // needing to know price groups exist at all. Sparse: a product with no
    // override row for this group keeps its plain selling_price untouched.
    // (Also promo-aware since Phase 25 — see resolveGroupPrices().)
    $groupPrices = resolveGroupPrices($pdo, $price_group_id, $product_ids);
    foreach ($groupPrices as $pid => $price) {
        if (isset($products_map[$pid])) {
            $products_map[$pid]['selling_price'] = $price;
        }
    }

    // 2026-11-03 (core/pos_quantity.php) — every line's quantity is checked BEFORE any stock
    // is touched: more than 0, at most 3 decimal places, and decimals only for goods sold by
    // measure (kg, litre, metre …). Without this a 0 or −1 line would have passed and pushed
    // stock UP. The unit is the selling unit's label when a known unit conversion is used,
    // otherwise the product's own unit. The cleaned quantity is what every step below uses.
    foreach ($items as $k => $item) {
        $db_product = $products_map[(int)($item['product_id'] ?? 0)] ?? null;
        if (!$db_product) continue; // reported as "not found" by the main loop below
        $qtyUnit = $db_product['unit'] ?? '';
        $lineUnitLabel = trim((string)($item['unit_label'] ?? ''));
        if ($lineUnitLabel !== '' && resolveUnitConversion($pdo, (int)$db_product['product_id'], $lineUnitLabel)) {
            $qtyUnit = $lineUnitLabel;
        }
        $cleanQty = posValidateLineQuantity($item['quantity'] ?? null, $qtyUnit, $db_product['product_name']);
        if (is_string($cleanQty)) {
            throw new Exception($cleanQty, 422);
        }
        $items[$k]['quantity'] = $cleanQty;
    }

    // Phase 23 (pos_upgrade_plan.md §8) — combo/bundle products. Every combo
    // line's component availability is checked BEFORE any stock is touched
    // anywhere in this sale — a combo with a short component blocks the
    // WHOLE sale up front with a clear error, never a partial failure after
    // other lines already decremented.
    require_once __DIR__ . '/../../core/pos_combo_products.php';
    foreach ($items as $item) {
        $pid = (int)$item['product_id'];
        $db_product = $products_map[$pid] ?? null;
        if (!$db_product || empty($db_product['is_combo'])) continue;
        // restaurant_plan.md Phase 7 — a dish with a recipe (no-stock item + recipe) is never
        // blocked by ingredient stock: kitchens rarely count every gram, so a missing record
        // must not stop lunch from selling. Its ingredients are still used up below and may
        // go under zero (shown as running low). Retail combos keep this check exactly.
        if (!empty($db_product['is_service'])) continue;
        $qty = floatval($item['quantity'] ?? 0);
        $shortfalls = checkComboAvailability($pdo, $pid, $qty, (int)$warehouse_id);
        if (!empty($shortfalls)) {
            $names = implode(', ', array_map(fn($s) => "{$s['product_name']} (need {$s['needed']}, have {$s['available']})", $shortfalls));
            throw new Exception(strtr(t('Insufficient stock for combo \'{0}\' component(s): {1}'), ['{0}' => $db_product['product_name'], '{1}' => $names]), 409);
        }
    }

    // Phase 26 (pos_upgrade_plan.md §9) — serial/IMEI-tracked lines. Every
    // serial-tracked line must carry EXACTLY one serial number per unit sold
    // (a serial is qty-always-1, not a decrementing pool), and every serial
    // number given must currently be in_stock for this product/warehouse —
    // validated up front, before any writes, for a clear pre-flight error
    // instead of a partial-failure mid-loop (same reasoning as the combo
    // check above). tenantFeatureEnabled('pos_advanced') double-checked here
    // too (Phase 13's runtime-double-check pattern) — a tenant whose
    // pos_advanced entitlement has been revoked sells a previously
    // serial-tracked product as a plain quantity-based line instead of
    // blocking the sale outright.
    $serialTrackingEnabled = function_exists('tenantFeatureEnabled') ? tenantFeatureEnabled('pos_advanced') : true;
    foreach ($items as $item) {
        $pid = (int)$item['product_id'];
        $db_product = $products_map[$pid] ?? null;
        if (!$db_product || empty($db_product['track_serials']) || !$serialTrackingEnabled) continue;
        $qty = (int)round(floatval($item['quantity'] ?? 0));
        $serials = array_values(array_filter(array_map('trim', (array)($item['serial_numbers'] ?? []))));

        if (count($serials) !== $qty) {
            throw new Exception(sprintf(t('Select exactly %d serial number(s) for \'%s\'.'), $qty, $db_product['product_name']), 422);
        }
        if (count($serials) !== count(array_unique($serials))) {
            throw new Exception(sprintf(t('Duplicate serial number selected for \'%s\'.'), $db_product['product_name']), 422);
        }
        $placeholders2 = implode(',', array_fill(0, count($serials), '?'));
        $chk = $pdo->prepare("SELECT COUNT(*) FROM product_serials WHERE product_id = ? AND warehouse_id = ? AND status = 'in_stock' AND serial_number IN ($placeholders2)");
        $chk->execute(array_merge([$pid, (int)$warehouse_id], $serials));
        if ((int)$chk->fetchColumn() !== count($serials)) {
            throw new Exception(sprintf(t('One or more selected serial numbers for \'%s\' are no longer available.'), $db_product['product_name']), 409);
        }
    }

    // Insert sale items and update inventory
    $itemStmt = $pdo->prepare("
        INSERT INTO pos_sale_items (
            sale_id, product_id, product_name, quantity, unit_price,
            promo_original_price,
            tax_rate, tax_amount, discount_rate, discount_amount, line_total,
            sold_unit_label, sold_unit_quantity
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    
    $stockStmt = $pdo->prepare("
        UPDATE products 
        SET stock_quantity = stock_quantity - ?,
            current_stock = current_stock - ?
        WHERE product_id = ?
    ");
    
    // Phase 16 (pos_upgrade_plan.md §8) — loss-control permission split. These
    // are the real security boundary; the client-side hiding in pos.php/
    // pos_scripts_new.php is UX only, never trusted on its own.
    // Prices are never changed at the till (2026-11-10, owner's decision): nobody — admins included — may
    // sell at a hand-typed price. A lower price for one customer is a Discount (pos_discount_override);
    // the price itself is changed where it is stored (the product, or the batch inside the shop).
    $can_price_override    = false;
    $can_discount_override = canEdit('pos_discount_override');

    foreach ($items as $item) {
        $pid = $item['product_id'];
        $db_product = $products_map[$pid] ?? null;

        if (!$db_product) {
            throw new Exception(strtr(t('Product ID {0} not found'), ['{0}' => $pid]), 404);
        }

        // A line still carrying a hand-typed price (a cart or held order saved before "Edit Price" was
        // removed): refused by name, never silently re-priced — the cashier must see the real total.
        if (!empty($item['manual_price_override'])) {
            throw new Exception(strtr(t('The price of \'{0}\' was typed by hand. Prices can no longer be changed at the till: remove \'{1}\' and add it again (use Discount for a lower price).'), ['{0}' => $db_product['product_name'], '{1}' => $db_product['product_name']]), 422);
        }

        // Phase 30 (pos_upgrade_plan.md §9) — modifier choices for this line,
        // resolved server-side FIRST (never trust the client's
        // price_adjustment/option_name) so the adjustment can be folded into
        // this line's true price below, before the discount-permission check
        // runs. Without this, a modifier that REDUCES price (e.g. "No Rice
        // -500") would look like an unauthorized discount to a cashier who
        // only holds pos_price_override, not pos_discount_override; a
        // modifier that raises price is unaffected either way since a
        // surcharge never trips that check. An unknown/inactive option_id is
        // silently skipped rather than failing the whole sale (mirrors how an
        // unknown unit_label is ignored below). $modOptions is reused
        // verbatim when persisting to pos_sale_item_modifiers further down —
        // no second query.
        $modOptions = [];
        $modifierAdjustmentTotal = 0.0;
        $chosenModifiers = is_array($item['modifiers'] ?? null) ? $item['modifiers'] : [];
        if (!empty($chosenModifiers)) {
            $modOptIds = array_values(array_unique(array_filter(array_map(
                fn($m) => (int)($m['option_id'] ?? 0), $chosenModifiers
            ))));
            if (!empty($modOptIds)) {
                $modPlaceholders = str_repeat('?,', count($modOptIds) - 1) . '?';
                $modStmt = $pdo->prepare("SELECT option_id, name, price_adjustment FROM modifier_options WHERE option_id IN ($modPlaceholders) AND status = 'active'");
                $modStmt->execute($modOptIds);
                $modOptions = $modStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($modOptions as $mo) {
                    $modifierAdjustmentTotal += (float)$mo['price_adjustment'];
                }
            }
        }

        // Phase 15 (pos_upgrade_plan.md §8) — unit conversion at the register.
        // Resolved BEFORE every other per-line step (price validation, stock
        // check, Phase 16 override guard, discount, FEFO) so all of them
        // uniformly operate on base-unit quantity/price — the conversion is
        // always resolved server-side from product_unit_conversions, never
        // trusted from the client's multiplier. Absent/empty unit_label =
        // base unit, item untouched (fully backward compatible).
        $sold_unit_label = trim((string)($item['unit_label'] ?? ''));
        $sold_unit_qty = null;
        if ($sold_unit_label !== '') {
            $conversion = resolveUnitConversion($pdo, (int)$pid, $sold_unit_label);
            if ($conversion) {
                $enteredQty = floatval($item['quantity'] ?? 0);
                $converted = convertToBaseUnit($conversion, $enteredQty, floatval($db_product['selling_price']));
                $sold_unit_qty = $enteredQty;
                $item['quantity'] = $converted['base_quantity'];
                $item['price'] = $converted['base_unit_price'];
                $item['discounted_price'] = $converted['base_unit_price'];
            } else {
                // Unknown unit label for this product — ignore it rather than
                // failing the sale; sells at the base unit exactly as if no
                // unit_label had been sent at all.
                $sold_unit_label = '';
            }
        }

        // Normalise per-line discount: clients may send discount_percentage /
        // discount_amount / discount instead of a pre-computed discounted_price.
        // discounted_price takes priority when present; otherwise derive it here
        // so the price resolution and discount calculation below work correctly.
        if (!isset($item['discounted_price']) || $item['discounted_price'] === null || $item['discounted_price'] === '') {
            $_rawPx   = floatval($item['price'] ?? $item['unit_price'] ?? 0);
            $_discPct = floatval($item['discount_percentage'] ?? $item['discount_percent'] ?? $item['discount_rate'] ?? 0);
            $_discAmt = floatval($item['discount_amount'] ?? $item['discount'] ?? 0);
            if ($_discPct > 0) {
                $item['discounted_price'] = round($_rawPx * (1 - $_discPct / 100), 4);
            } elseif ($_discAmt > 0) {
                $item['discounted_price'] = max(0.0, $_rawPx - $_discAmt);
            }
        }

        // Validate Price
        $requested_price = floatval($item['discounted_price'] ?? $item['price'] ?? $item['unit_price'] ?? 0);
        $min_price = floatval($db_product['min_selling_price']);

        // Allow a small epsilon for float comparison.
        // Smart POS (Simple Mode) has no minimum selling price — never refuse a price
        // because of it (core/pos_min_price.php). Full BMS keeps the check.
        require_once __DIR__ . '/../../core/pos_min_price.php';
        if (!posMinPriceOff() && $requested_price < ($min_price - 0.01)) {
            throw new Exception(strtr(t('Price for \'{0}\' is below minimum selling price.'), ['{0}' => $db_product['product_name']]), 422);
        }
        
        // Calculate item values
        $qty = floatval($item['quantity']);

        // RESERVATION CHECK: Ensure we don't sell project-reserved stock (unless it's THIS project)
        if (!$db_product['is_service']) {
            $general_avail = floatval($db_product['general_available']);
            $project_avail = floatval($db_product['project_available'] ?? 0);
            $total_allowed = $general_avail + ($project_id > 0 ? $project_avail : 0);

            if ($qty > $total_allowed) {
                $msg = strtr(t('Insufficient stock for \'{0}\'. '), ['{0}' => $db_product['product_name']]);
                if ($project_id > 0) {
                    $msg .= "Available for this project: $total_allowed (General: $general_avail, Project Reserved: $project_avail)";
                } else {
                    $msg .= "Available (excluding projects): $general_avail";
                }
                throw new Exception($msg, 409);
            }
        }

        // Phase 16 (pos_upgrade_plan.md §8) — base price resolved server-side,
        // never trusted from the client unless explicitly overridden by a
        // permitted cashier (see core/pos_override_guard.php).
        $priceResolution = resolvePosLineBasePrice($item, $db_product, $can_price_override);
        $original_price = $priceResolution['original_price'];
        if ($priceResolution['requested_price'] !== null) {
            $requested_price = $priceResolution['requested_price'];
        }
        // Phase 30 — fold the server-validated modifier total into this
        // line's TRUE price (not a discount). (A hand-typed price never gets
        // this far — it is refused at the top of the loop.)
        $original_price += $modifierAdjustmentTotal;

        // Never above the stored price (2026-11-10): a plain line (no other unit — a unit may be priced on its
        // own) is charged at most the shop's price (+ add-ons). A higher figure can only come from a stale or
        // crafted cart, so the price at the till is never raised. A LOWER figure stays a discount, checked below.
        if ($sold_unit_label === '' && $requested_price > $original_price + 0.01) {
            $requested_price = $original_price;
        }
        $tax_rate = floatval($item['tax_rate'] ?? 0);
        $discount_percent = floatval($item['discount_percent'] ?? 0);

        $item_original_total = $original_price * $qty;
        $item_discounted_total = $requested_price * $qty;

        $item_discount_amount = $item_original_total - $item_discounted_total;

        // A real discount on this line requires pos_discount_override.
        // Rejects outright rather than silently clamping: an unauthorized
        // discount attempt on a live sale is worth surfacing as an error, not
        // quietly overriding the price the cashier saw on screen.
        assertPosLineDiscountPermitted($item_discount_amount, $can_discount_override, $db_product['product_name']);
        $item_tax_amount = $item_discounted_total * ($tax_rate / 100);
        
        // Update global sums
        $calculated_subtotal += $item_original_total;
        $calculated_discount += $item_discount_amount;
        $calculated_tax += $item_tax_amount;
        
        // Phase 25 (pos_upgrade_plan.md §9) — cosmetic "was / now" strikethrough
        // on the printed receipt: only set when this product had an active
        // promo at sale time, and only when it actually undercuts the catalog
        // price (defensive — never shows a "was" lower than "now").
        $promo_original_price = null;
        if (in_array((int)$pid, $activePromoProductIds, true)) {
            $catalogPrice = $catalogSellingPrices[$pid] ?? null;
            if ($catalogPrice !== null && $catalogPrice > $original_price) {
                $promo_original_price = $catalogPrice;
            }
        }

        // Prepare DB record
        $itemStmt->execute([
            $sale_id,
            $pid,
            $db_product['product_name'], // Use DB name to be safe
            $qty,
            $original_price,
            $promo_original_price,
            $tax_rate,
            $item_tax_amount,
            $discount_percent,
            $item_discount_amount,
            $item_discounted_total, // line_total (excluding tax usually, or including? let's assume excluding since tax is separate)
            $sold_unit_label !== '' ? $sold_unit_label : null,
            $sold_unit_qty,
        ]);
        $sale_item_id = (int)$pdo->lastInsertId();

        // restaurant_plan.md Phase 2 — a restaurant line's kitchen note ("less salt")
        // is kept on the sale line. Only runs when a note was sent; a retail sale
        // never carries one, so its insert above is unchanged.
        $item_note = trim((string)($item['note'] ?? ''));
        if ($item_note !== '') {
            $pdo->prepare("UPDATE pos_sale_items SET description = ? WHERE sale_item_id = ?")
                ->execute([mb_substr($item_note, 0, 200), $sale_item_id]);
        }

        // Phase 30 (pos_upgrade_plan.md §9) — persist the modifier choices
        // already resolved server-side above (same $modOptions — no second
        // query) now that $sale_item_id exists.
        if (!empty($modOptions)) {
            $insModStmt = $pdo->prepare("
                INSERT INTO pos_sale_item_modifiers (sale_item_id, option_id, option_name, price_adjustment, created_at)
                VALUES (?, ?, ?, ?, NOW())
            ");
            foreach ($modOptions as $mo) {
                $insModStmt->execute([$sale_item_id, $mo['option_id'], $mo['name'], $mo['price_adjustment']]);
            }
        }

        // Phase 23 (pos_upgrade_plan.md §8) — a combo product carries no
        // stock of its own; selling it decrements each COMPONENT's stock
        // instead (availability for the whole cart was already verified
        // above, before any writes started).
        if (!empty($db_product['is_combo'])) {
            consumeComboComponents($pdo, $pid, $qty, (int)$warehouse_id, $project_id, $sale_id, $receipt_number, $_SESSION['user_id']);
        } elseif (!$db_product['is_service']) {
            // Phase 26 (pos_upgrade_plan.md §9) — a serial-tracked line locks
            // its specific serial(s) instead of drawing from FEFO batches;
            // already validated available above, this is the real
            // row-locked consumption. A hard failure here (should be
            // unreachable given the pre-check, but a concurrent sale could
            // theoretically win the race) rolls back the whole sale rather
            // than silently under-selling a specific physical unit.
            if (!empty($db_product['track_serials']) && $serialTrackingEnabled) {
                $serials = array_values(array_filter(array_map('trim', (array)($item['serial_numbers'] ?? []))));
                $consumedSerials = consumeSerials($pdo, $pid, (int)$warehouse_id, $serials, $sale_item_id);
                if (count($consumedSerials) !== count($serials)) {
                    throw new Exception(sprintf(t('A selected serial number for \'%s\' was just sold by another transaction. Please reselect.'), $db_product['product_name']), 409);
                }
            } else {
                // Phase 17b (pos_upgrade_plan.md §8) — FEFO batch consumption, a
                // bookkeeping layer on top of the product_stocks decrement below,
                // not a replacement for it. No-op for a product with no open
                // batches in this warehouse (not batch-tracked).
                consumeFefoBatches($pdo, $pid, (int)$warehouse_id, $qty, $sale_item_id);
            }

            // 1. Global Update
            $stockStmt->execute([ $qty, $qty, $pid ]);

            // 2. Warehouse Update
            if ($warehouse_id) {
                 // Logic: If it's a project sale, we deduct from reserved_quantity first.
                 $reserved_deduction = 0;
                 if ($project_id > 0) {
                     $current_reserved = floatval($db_product['current_warehouse_reserved']);
                     $reserved_deduction = min($qty, $current_reserved);
                 }
                 
                 $psStmt = $pdo->prepare("
                    UPDATE product_stocks 
                    SET stock_quantity = IFNULL(stock_quantity, 0) - ?,
                        reserved_quantity = GREATEST(0, IFNULL(reserved_quantity, 0) - ?)
                    WHERE product_id = ? AND warehouse_id = ?
                 ");
                 $psStmt->execute([ $qty, $reserved_deduction, $pid, $warehouse_id ]);
            }

            // 3. Log Stock Movement (sale_out — was the invalid 'out' literal
            //    which MySQL silently truncated to '' and showed as "OTHER").
            recordStockMovement($pdo, [
                'product_id'       => $pid,
                'warehouse_id'     => $warehouse_id,
                'project_id'       => $project_id,
                'movement_type'    => 'sale_out',
                'quantity'         => $qty,
                'reference_id'     => $sale_id,
                'reference_type'   => 'pos_sale',
                'reference_number' => $receipt_number,
                'created_by'       => $_SESSION['user_id'],
                'notes'            => "POS Sale #$receipt_number",
            ]);
        }
    }
    
    $calculated_total = ($calculated_subtotal - $calculated_discount) + $calculated_tax;

    // Phase 11 (pos_upgrade_plan.md §7) — loyalty point redemption. Applied as
    // an additional discount on top of the server-recomputed total (never
    // trusting a client-supplied discount amount); folded into
    // $calculated_discount so it flows through the existing UPDATE below with
    // no new columns needed. Points can only be redeemed against a registered
    // customer — a walk-in sale can't have accrued any to begin with.
    require_once __DIR__ . '/../../core/pos_loyalty.php';
    $loyalty_points_redeemed = 0;
    $redeem_points_requested = max(0, (int)($input['redeem_points'] ?? 0));
    if ($redeem_points_requested > 0) {
        $redeemResult = redeemLoyaltyPoints($pdo, $customer_id, $redeem_points_requested, $sale_id, $user_id);
        if ($redeemResult['error']) {
            throw new Exception($redeemResult['error'], 422);
        }
        $loyalty_points_redeemed = $redeemResult['points'];
        $loyalty_discount = min($redeemResult['discount'], $calculated_total);
        $calculated_discount += $loyalty_discount;
        $calculated_total = round($calculated_total - $loyalty_discount, 2);
    }

    // Finalise the payment model against the server-recomputed total.
    $amount_paid_now = max(0.0, min($amount_paid_now, $calculated_total));
    if ($amount_paid_now >= $calculated_total - 0.01)      $final_payment_status = 'paid';
    elseif ($amount_paid_now > 0.01)                       $final_payment_status = 'partial';
    else                                                   $final_payment_status = 'pending';
    $balance_due = round($calculated_total - $amount_paid_now, 2);

    // Non-credit payment methods must collect the full amount at the register.
    // A balance_due here means the client's total was stale (e.g. discounts
    // ignored on a previous attempt). Reject with a clear error rather than
    // silently leaving the customer with an unexpected debt.
    if (!$is_credit && $balance_due > 0.01) {
        throw new Exception(
            sprintf(t('Amount tendered (%s) is less than the sale total (%s). Check your discounts or totals and resubmit.'),
                number_format($amount_paid_now, 2), number_format($calculated_total, 2)),
            422
        );
    }

    // Phase 19 (pos_upgrade_plan.md §8) — customer credit-limit enforcement.
    // Only a real credit EXPOSURE (balance_due > 0) is checked — a "credit"
    // sale paid in full via a deposit carries no actual risk. A manager
    // (canEdit('pos')) can explicitly override a blocked sale by re-submitting
    // with override_credit_limit=1 — the flag itself is meaningless without
    // that permission, checked fresh server-side, never trusted from the client.
    if ($is_credit && $balance_due > 0.01) {
        $overrideRequested = !empty($input['override_credit_limit']);
        $overridePermitted = $overrideRequested && canEdit('pos');
        $custNameStmt = $pdo->prepare("SELECT customer_name FROM customers WHERE customer_id = ?");
        $custNameStmt->execute([$customer_id]);
        $custName = $custNameStmt->fetchColumn() ?: ('#' . $customer_id);
        assertPosCreditLimitPermitted($pdo, (int)$customer_id, $balance_due, $overridePermitted, $custName, (int)$sale_id);

        if ($overridePermitted) {
            logAudit($pdo, $user_id, 'pos_credit_limit_override', [
                'entity_type' => 'pos_sale', 'entity_id' => $sale_id,
                'new_values' => ['customer_id' => $customer_id, 'balance_due' => $balance_due],
            ]);
        }
    }

    // Update the main sale record with calculated values + authoritative status.
    $updateSaleStmt = $pdo->prepare("
        UPDATE pos_sales
        SET subtotal = ?, discount_amount = ?, tax_amount = ?, grand_total = ?, payment_status = ?
        WHERE sale_id = ?
    ");
    $updateSaleStmt->execute([
        $calculated_subtotal,
        $calculated_discount,
        $calculated_tax,
        $calculated_total,
        $final_payment_status,
        $sale_id
    ]);

    // Phase 11 — earn loyalty points on the final (post-redemption) total.
    $loyalty_points_earned = awardLoyaltyPoints($pdo, $customer_id, $sale_id, $calculated_total, $user_id);
    if ($loyalty_points_earned > 0 || $loyalty_points_redeemed > 0) {
        $pdo->prepare("UPDATE pos_sales SET loyalty_points_earned = ?, loyalty_points_redeemed = ? WHERE sale_id = ?")
            ->execute([$loyalty_points_earned, $loyalty_points_redeemed, $sale_id]);
    }

    // Record the initial payment (deposit/full) against the sale, if any was collected.
    // Guarded: the pos_sale_payments table ships with migration 2026_06_08; on a server
    // where that migration has not run yet, skip the payment-ledger row rather than fail
    // the whole sale (mirrors the table-existence guard in api/pos/get_sales.php).
    if ($amount_paid_now > 0.01) {
        $hasPayTable = false;
        try { $hasPayTable = (bool)$pdo->query("SHOW TABLES LIKE 'pos_sale_payments'")->fetch(); } catch (Throwable $e) {}
        if ($hasPayTable) {
            $pmRow = in_array($receipt_method, ['cash','card','mobile_money','bank_transfer','voucher','loyalty_points'], true) ? $receipt_method : 'cash';
            $pdo->prepare("
                INSERT INTO pos_sale_payments (sale_id, amount, payment_method, reference, notes, received_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ")->execute([$sale_id, $amount_paid_now, $pmRow, $receipt_number, ($is_credit ? 'Deposit at sale' : 'Paid at sale'), $user_id, $sale_date_value]);
        }
    }

    // Record cash transaction if shift exists — only the CASH actually received.
    // For credit sales, only count a genuine partial deposit (less than the total);
    // a full-amount payment on a credit sale means cash was not actually tendered.
    if ($payment_method === 'cash') {
        $cash_received = $amount_paid_now;
    } elseif ($is_credit && $deposit_method === 'cash' && $amount_paid_now > 0
              && ($amount_paid_now < $calculated_total - 0.01 || isset($input['deposit_method']))) {
        // (an older client sending the full total on a credit sale did not tender cash; a client
        //  that names deposit_method did)
        $cash_received = $amount_paid_now;
    } else {
        $cash_received = 0.0;
    }
    if ($shift_id) {
        if ($cash_received > 0) {
            $pdo->prepare("
                INSERT INTO cash_register_transactions (
                    shift_id, transaction_type, amount, payment_method, reference_number, sale_id, created_by, created_at
                ) VALUES (?, 'sale', ?, 'cash', ?, ?, ?, ?)
            ")->execute([$shift_id, $cash_received, $receipt_number, $sale_id, $user_id, $sale_date_value]);
        } elseif ($payment_method === 'split' && isset($split_details['cash']) && $split_details['cash'] > 0) {
            $pdo->prepare("
                INSERT INTO cash_register_transactions (
                    shift_id, transaction_type, amount, payment_method, reference_number, created_by, created_at
                ) VALUES (?, 'sale', ?, 'cash', ?, ?, ?)
            ")->execute([$shift_id, $split_details['cash'], $receipt_number, $user_id, $sale_date_value]);
        }
    }

    // IN-5 (money.md): post the sale to the canonical ledger — revenue + COGS.
    //   Revenue: Dr Cash/Bank (paid) + Dr AR (balance) / Cr Sales / Cr Output VAT
    //   COGS:    Dr COGS / Cr Inventory  (Σ qty × products.cost_price)
    // Best-effort: never fails the sale (postPosSale does not throw); idempotent.
    require_once __DIR__ . '/../../core/sales_posting.php';
require_once __DIR__ . '/../../core/bank_register.php';  // recordBankTransaction

    // A sale dated on an earlier day (old sale, or an offline sale synced later)
    // dates its stock movements on that day too — the lines above, combo
    // components included, all carry reference_type 'pos_sale'.
    if ($effective_date !== date('Y-m-d')) {
        $pdo->prepare("UPDATE stock_movements SET movement_date = ? WHERE reference_type = 'pos_sale' AND reference_id = ?")
            ->execute([$effective_date, $sale_id]);
    }

    // An old sale may not land inside a bank reconciliation that is already
    // finalized for the account its payment goes into.
    if ($is_old_sale && $amount_paid_now > 0) {
        $old_lock = posOldSaleReconLock($pdo, (int)posReceiptAccountId($pdo, $receipt_method), $effective_date);
        if ($old_lock) {
            throw new Exception(sprintf(
                t('The account this payment goes into is reconciled for %s to %s (%s). An old sale cannot be added inside that period.'),
                $old_lock['period_start'], $old_lock['period_end'], $old_lock['reconciliation_number']
            ), 409);
        }
    }

    // 2026-11-14 — fix each line's buying cost now (its batch cost, after FEFO above), so a later
    // return or batch edit can never change what this sale cost.
    posStampSaleLineCosts($pdo, (int)$sale_id);

    $glPost = postPosSale(
        $pdo, (int)$sale_id, $receipt_method, (float)$amount_paid_now, (float)$balance_due,
        (float)$calculated_total, (float)$calculated_tax, $effective_date, $receipt_number,
        $project_id !== null ? (int)$project_id : null, (int)$user_id
    );
    // Accountability: a sale is never blocked by accounting, but if it could not post to the
    // ledger (e.g. a control account isn't configured) we record a warning so the missing
    // double-entry is visible and recoverable — never silently lost.
    if (empty($glPost['revenue'])) {
        logActivity($pdo, $user_id, 'POS Sale GL warning',
            "POS Sale #$receipt_number (id $sale_id) did NOT post to the ledger: " . ($glPost['reason'] ?: 'unknown'));
    }

    // Bank register — deposit for the cash/payment received at the POS terminal
    if ($amount_paid_now > 0) {
        try {
            $posAccount = posReceiptAccountId($pdo, $receipt_method);
            if ($posAccount) {
                recordBankTransaction($pdo, (int)$posAccount, $amount_paid_now, 'deposit',
                    $effective_date, $receipt_number,
                    "POS Sale #{$receipt_number}", $user_id);
            }
        } catch (Throwable $e) {
            // Best-effort: never block the sale for a bank register failure
            error_log("POS bank register warning #{$receipt_number}: " . $e->getMessage());
        }
    }

    if ($is_old_sale) {
        $pdo->prepare("UPDATE pos_sales SET is_past_entry = 1 WHERE sale_id = ?")->execute([$sale_id]);
    }

    // Online orders on this sale (online menu / online shop): link the receipt and close them,
    // inside this transaction — a line from another shop or an order already paid elsewhere
    // stops the sale here (core/online_order_record.php).
    require_once __DIR__ . '/../../core/online_order_record.php';
    $online_order_codes = oorAttachSale($pdo, $items, (int)$sale_id, (int)$warehouse_id, (bool)$keep_table);

    // restaurant_order_flow_plan.md — the bill is closed: the table's open kitchen tickets belong to
    // this sale now (ready food → served; food still cooking stays on the kitchen screen). A paid
    // table-less online pickup's tickets likewise. Same transaction as the sale.
    require_once __DIR__ . '/../../core/restaurant_order_flow.php';
    if (rofReady($pdo)) {
        if ($table_id && !$keep_table) {
            rofCloseOnBill($pdo, (int)$warehouse_id, (int)$table_id, (int)$sale_id, (int)$user_id);
        }
        if ($online_order_codes && !$table_id) {
            $ohs = $pdo->prepare("SELECT hold_id FROM restaurant_online_orders WHERE sale_id = ? AND hold_id IS NOT NULL");
            $ohs->execute([(int)$sale_id]);
            foreach ($ohs->fetchAll(PDO::FETCH_COLUMN) as $ohid) rofCloseHoldOnSale($pdo, (int)$ohid, (int)$sale_id);
        }
    }

    $pdo->commit();

    if ($online_order_codes) {
        logActivity($pdo, $user_id, 'Online order paid', 'Online order ' . implode(', ', $online_order_codes) . " paid on POS receipt #$receipt_number");
    }

    // An old sale that landed in a closed shift (the cashier's own, or the
    // back-dated one) refreshes that shift's saved Z-report figures.
    if ($is_old_sale && ($shift['status'] ?? '') !== 'active') {
        try {
            posOldSaleRecomputeShift($pdo, (int)$shift_id);
        } catch (Throwable $e) {
            error_log("POS old sale shift recompute warning #{$receipt_number}: " . $e->getMessage());
        }
    }
    if ($is_old_sale) {
        logAudit($pdo, $user_id, 'pos_old_sale', [
            'entity_type' => 'pos_sale',
            'entity_id'   => $sale_id,
            'new_values'  => ['receipt_number' => $receipt_number, 'sold_at' => $sale_date_value,
                              'shift_id' => (int)$shift_id, 'shift_created' => !empty($shift['created']),
                              'grand_total' => round($calculated_total, 2)],
        ]);
    }

    // Phase 30 (pos_upgrade_plan.md §9) — closing a table's bill frees the
    // table for the next guest. Best-effort, after commit: a failure here
    // must never undo an already-completed sale. The held order itself
    // (pos_held_sales) is cleared by the existing client-side call to
    // delete_held_sale.php once it sees this response's success=true —
    // unchanged by this phase.
    if ($table_id && !$keep_table) {
        try {
            $pdo->prepare("UPDATE restaurant_tables SET status = 'available', updated_at = NOW() WHERE table_id = ?")
                ->execute([$table_id]);
            // restaurant_plan.md Phase 2 — the bill is paid, so the table's open order
            // is closed too (the old comment above assumed the browser deleted it; it
            // never did, which left paid orders showing on the table).
            $pdo->prepare("UPDATE pos_held_sales SET status = 'loaded', loaded_at = NOW() WHERE table_id = ? AND status = 'held'")
                ->execute([$table_id]);
        } catch (Throwable $e) {
            error_log("POS Phase 30 table-release warning for table_id={$table_id}: " . $e->getMessage());
        }
    }

    // Platform SMS (sms_plan.md C): "credit sale recorded" to the customer, when the company switched it on.
    // Queued after commit (never undoes the sale); a back-dated old sale is history, so it texts nobody.
    if ($is_credit && $balance_due > 0.01 && !empty($customer_id) && !$is_old_sale) {
        require_once __DIR__ . '/../../core/sms_events.php';
        smsEventFire($pdo, 'credit_sale', [
            'customer_id' => (int)$customer_id, 'context_id' => (int)$sale_id, 'warehouse_id' => $warehouse_id ?: null, 'created_by' => (int)$user_id,
            'dedupe_key' => 'credit_sale:' . (int)$sale_id,
            'vars' => ['receipt_no' => $receipt_number, 'amount' => smsMoney($calculated_total), 'paid' => smsMoney($amount_paid_now),
                       'balance' => smsMoney($balance_due), 'date' => date('d/m/Y', strtotime((string)$sale_date_value))],
        ]);
    }

    // Log the activity
    $username = $_SESSION['username'] ?? 'User';
    logActivity($pdo, $user_id, 'Create POS Sale', "$username created POS Sale #$receipt_number (Total: " . number_format($calculated_total, 2) . ")"
        . ($is_old_sale ? " — old sale dated $sale_date_value" : ''));

    echo json_encode([
        'success' => true,
        'message' => $balance_due > 0.01
            ? sprintf(t('Sale recorded on credit. Balance due: %s'), number_format($balance_due, 2))
            : t('Sale completed successfully'),
        'sale_id' => $sale_id,
        'receipt_number' => $receipt_number,
        'payment_status' => $final_payment_status,
        'amount_paid' => round($amount_paid_now, 2),
        'balance_due' => $balance_due,
        'loyalty_points_earned' => $loyalty_points_earned,
        'loyalty_points_redeemed' => $loyalty_points_redeemed,
        'is_old_sale' => $is_old_sale,
        'sale_date' => $sale_date_value,
        'shift_code' => $is_old_sale ? ($shift['shift_code'] ?? null) : null,
        'shift_created' => $is_old_sale && !empty($shift['created']),
        'online_orders' => $online_order_codes,
    ]);

} catch (RofException $e) {
    // restaurant_order_flow_plan.md — kitchen not served yet / cooked food removed: the till acts on error_code.
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(409);
    echo json_encode($e->toArray());
} catch (PosCreditLimitExceededException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(409);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'error_code' => 'credit_limit_exceeded',
        // Phase 19 — told to the client so it knows whether to even offer an
        // "Override" retry; the flag is meaningless without this permission,
        // re-checked fresh server-side on the retry regardless.
        'can_override' => canEdit('pos'),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if (!($e instanceof Exception)) error_log('process_sale: ' . $e->getMessage());
    // Use the exception code as HTTP status when it's a known business/validation code;
    // fall back to 500 for unexpected errors.
    $httpCode = in_array((int)$e->getCode(), [403, 404, 409, 422], true) ? (int)$e->getCode() : 500;
    http_response_code($httpCode);
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
?>
