<?php
// scope-audit: skip — acts on one POS sale by primary key under canCreate('pos'); POS project scope deferred (see pos.php)
/**
 * API: Create a POS Sales Return / Refund
 * ----------------------------------------------------------------------------
 * Returns selected items (partial or full) from a completed POS sale. Creates a
 * dedicated RETURN row in pos_sales (is_return_sale = 1, original_sale_id set,
 * positive amounts), restocks the returned goods, refunds the cash drawer, and
 * marks the original sale `partially_refunded` or `refunded`.
 *
 * The return row is contra-revenue: the Income Statement keeps the original
 * sale's gross revenue/COGS and subtracts the return (net) + restocked cost — so
 * there is no double-count. Voiding an entire mistaken sale is a different action
 * (api/pos/void_sale.php); this one is a goods return.
 *
 * POST (form-encoded):
 *   original_sale_id, reason, refund_method (cash|card|mobile_money|bank_transfer),
 *   items = JSON array of { sale_item_id, return_qty }
 * Permission: canCreate('pos')
 */
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/mobile_auth.php'; mobileBearerAuth(); mobileJsonBody();
// Respect the caller's saved language preference (set by header.php on their
// last page load) so t()-wrapped messages below come back in the right
// language, not always English.
if (isset($_SESSION['user_lang'])) {
    loadLanguage($_SESSION['user_lang']);
}

require_once __DIR__ . '/../../core/permissions.php';
require_once __DIR__ . '/../../core/stock_ledger.php';
require_once __DIR__ . '/../../core/warehouse_scope.php';
require_once __DIR__ . '/../../core/pos_batch_consumption.php';
require_once __DIR__ . '/../../core/pos_serial_tracking.php';
require_once __DIR__ . '/../../core/pos_combo_products.php';
require_once __DIR__ . '/../../core/pos_quantity.php';
require_once __DIR__ . '/../../core/code_generator.php';
require_once __DIR__ . '/../../core/sales_posting.php';
require_once __DIR__ . '/../../core/pos_line_cost.php';

header('Content-Type: application/json');

if (!isAuthenticated()) { http_response_code(401); echo json_encode(['success' => false, 'message' => t('Unauthorized')]); exit; }
if (!canCreate('pos'))  { http_response_code(403); echo json_encode(['success' => false, 'message' => wLabel('You do not have permission to process POS returns', 'You do not have permission to process returns')]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success' => false, 'message' => t('Method not allowed')]); exit; }
if (empty($_SERVER['HTTP_AUTHORIZATION'])) csrf_check();

$original_sale_id = (int)($_POST['original_sale_id'] ?? 0);
$reason           = trim($_POST['reason'] ?? '');
$refund_method    = $_POST['refund_method'] ?? 'cash';
$itemsRaw         = $_POST['items'] ?? '';

// Idempotency: a client_uuid (valid UUID v4) lets the Flutter app retry safely.
// If this UUID is already in pos_sales (is_return_sale=1), return the original
// result immediately without touching any data.
$return_client_uuid = '';
$rawReturnUuid = trim($_POST['client_uuid'] ?? '');
if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $rawReturnUuid)) {
    $return_client_uuid = $rawReturnUuid;
    try {
        global $pdo;
        $rDupChk = $pdo->prepare("SELECT sale_id, receipt_number, payment_status FROM pos_sales WHERE client_uuid = ? AND is_return_sale = 1 LIMIT 1");
        $rDupChk->execute([$return_client_uuid]);
        if ($rDup = $rDupChk->fetch(PDO::FETCH_ASSOC)) {
            header('Content-Type: application/json');
            echo json_encode([
                'success'        => true,
                'idempotent'     => true,
                'message'        => t('Return already recorded.'),
                'return_id'      => (int)$rDup['sale_id'],
                'receipt_number' => $rDup['receipt_number'],
            ]);
            exit;
        }
    } catch (PDOException $_rIdemp) {
        $return_client_uuid = ''; // column may not exist yet — proceed normally
    }
}

$allowed_methods = ['cash', 'card', 'mobile_money', 'bank_transfer'];
if (!in_array($refund_method, $allowed_methods, true)) { echo json_encode(['success' => false, 'message' => t('Invalid refund method.')]); exit; }
if ($original_sale_id <= 0) { echo json_encode(['success' => false, 'message' => t('Invalid original sale.')]); exit; }
if ($reason === '')         { echo json_encode(['success' => false, 'message' => t('A return reason is required.')]); exit; }

$requested = json_decode($itemsRaw, true);
if (!is_array($requested) || count($requested) === 0) { echo json_encode(['success' => false, 'message' => t('Select at least one item to return.')]); exit; }
// Normalise: sale_item_id => return_qty (>0)
$want = [];
foreach ($requested as $r) {
    $iid = (int)($r['sale_item_id'] ?? 0);
    $rq  = round((float)($r['return_qty'] ?? 0), 3); // same 3 decimal places as the sale line
    if ($iid > 0 && $rq > 0) $want[$iid] = ($want[$iid] ?? 0) + $rq;
}
if (!$want) { echo json_encode(['success' => false, 'message' => t('Nothing to return.')]); exit; }

try {
    global $pdo;
    $pdo->beginTransaction();

    // Lock + validate the original.
    $st = $pdo->prepare("SELECT * FROM pos_sales WHERE sale_id = ? FOR UPDATE");
    $st->execute([$original_sale_id]);
    $orig = $st->fetch(PDO::FETCH_ASSOC);
    if (!$orig)                               { throw new Exception(t('Original sale not found.')); }
    if ((int)$orig['is_return_sale'] === 1)   { throw new Exception(t('Cannot return a return transaction.')); }
    if (!in_array($orig['sale_status'], ['completed', 'partially_refunded'], true)) {
        throw new Exception(strtr(t('Only completed sales can be returned (status: {0}).'), ['{0}' => $orig['sale_status']]));
    }

    $warehouse_id = $orig['warehouse_id'] !== null && $orig['warehouse_id'] !== '' ? (int)$orig['warehouse_id'] : null;
    $project_id   = $orig['project_id']   !== null && $orig['project_id']   !== '' ? (int)$orig['project_id']   : null;

    if ($warehouse_id !== null && !userCan('warehouse', $warehouse_id)) {
        throw new Exception(isShopLabel(true) ? t('Access denied: this shop is not in your assigned scope.') : t('Access denied: this warehouse is not in your assigned scope.'));
    }

    // Load the original lines being returned, with returnable balance + product flags.
    $lineStmt = $pdo->prepare("SELECT psi.*, p.is_service, p.is_combo, p.unit AS product_unit
                                 FROM pos_sale_items psi
                            LEFT JOIN products p ON p.product_id = psi.product_id
                                WHERE psi.sale_id = ?");
    $lineStmt->execute([$original_sale_id]);
    $origLines = [];
    foreach ($lineStmt->fetchAll(PDO::FETCH_ASSOC) as $l) { $origLines[(int)$l['sale_item_id']] = $l; }

    // Validate each requested return against the returnable balance.
    $toReturn = [];
    foreach ($want as $iid => $rq) {
        if (!isset($origLines[$iid])) { throw new Exception(t('Line not part of this sale.')); }
        $l = $origLines[$iid];
        $already    = (float)$l['returned_quantity'];
        $returnable = (float)$l['quantity'] - $already;
        if ($rq > $returnable + 0.0001) {
            throw new Exception(strtr(t('Cannot return {0} of \'{1}\' — only {2} remaining.'), ['{0}' => $rq, '{1}' => $l['product_name'], '{2}' => $returnable]));
        }
        // 2026-11-03 — a part (0.5) may come back only for goods sold by measure (kg, litre …),
        // or when the sale line itself was a part. Half a bottle can't be returned.
        $retUnit = trim((string)($l['sold_unit_label'] ?? '')) !== '' ? $l['sold_unit_label'] : ($l['product_unit'] ?? '');
        $lineWasPart = abs((float)$l['quantity'] - round((float)$l['quantity'])) > 0.0000001;
        if (abs($rq - round($rq)) > 0.0000001 && !$lineWasPart && !posUnitAllowsDecimal($retUnit)) {
            throw new Exception(sprintf(t("'%s' is sold in whole numbers. Enter a quantity without decimals."), $l['product_name']));
        }
        $toReturn[$iid] = $rq;
    }

    // Money for the return row (positive amounts; proportional to the original line).
    $r_subtotal = 0.0; $r_discount = 0.0; $r_tax = 0.0; $r_grand = 0.0;
    foreach ($toReturn as $iid => $rq) {
        $l   = $origLines[$iid];
        $q   = max((float)$l['quantity'], 1e-9);
        $r_subtotal += (float)$l['unit_price']       * $rq;          // gross (pre-discount)
        $r_discount += ((float)$l['discount_amount'] / $q) * $rq;
        $r_tax      += ((float)$l['tax_amount']      / $q) * $rq;
        $r_grand    += ((float)$l['line_total']      / $q) * $rq + ((float)$l['tax_amount'] / $q) * $rq;
    }
    $r_subtotal = round($r_subtotal, 2); $r_discount = round($r_discount, 2);
    $r_tax = round($r_tax, 2);           $r_grand = round($r_grand, 2);

    // Shift: operator's active shift, else fall back to the original sale's shift (NOT NULL column).
    $shiftStmt = $pdo->prepare("SELECT shift_id FROM cash_register_shifts WHERE user_id = ? AND status = 'active' LIMIT 1");
    $shiftStmt->execute([$_SESSION['user_id']]);
    $shift_id = $shiftStmt->fetchColumn() ?: (int)$orig['shift_id'];

    // 2026-11-11 — sequential, company-prefixed (BJP-RET-0001), allocated inside this transaction.
    $return_receipt = nextCode($pdo, 'RET');

    // A credit sale that is not fully paid: the return first comes off what the customer still owes;
    // only the rest (if any) is paid back. Recorded as a 'return_credit' line in pos_sale_payments, so
    // every "balance due" (Who Owes Me, Receive Payment, the sales list) drops by itself.
    $to_balance = 0.0;
    if (posReturnCreditReady($pdo)) {
        $paidSoFar = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM pos_sale_payments WHERE sale_id = " . (int)$original_sale_id)->fetchColumn();
        $owed      = round((float)$orig['grand_total'] - $paidSoFar, 2);
        if ($owed > 0.009) $to_balance = round(min($owed, $r_grand), 2);
    }
    $cash_back = round($r_grand - $to_balance, 2);

    // Create the return header.
    $pdo->prepare("INSERT INTO pos_sales
                      (client_uuid, receipt_number, shift_id, user_id, customer_id, customer_name, warehouse_id, project_id,
                       subtotal, discount_amount, tax_amount, grand_total,
                       payment_method, payment_status, sale_status,
                       is_return_sale, original_sale_id, return_reason, sale_date, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'paid', 'refunded', 1, ?, ?, NOW(), NOW())")
        ->execute([
            $return_client_uuid ?: null,
            $return_receipt, $shift_id, $_SESSION['user_id'], $orig['customer_id'], $orig['customer_name'],
            $warehouse_id, $project_id, $r_subtotal, $r_discount, $r_tax, $r_grand,
            // Nothing paid back (all of it came off the balance): the return's method says so.
            $cash_back > 0.009 ? $refund_method : 'credit', $original_sale_id, $reason,
        ]);
    $return_id = (int)$pdo->lastInsertId();

    // Return lines + restock + flag the originals.
    $insLine = $pdo->prepare("INSERT INTO pos_sale_items
                                 (sale_id, product_id, product_name, quantity, unit_price, tax_rate, tax_amount, discount_rate, discount_amount, line_total)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    // 2026-11-14 — the return line carries the buying cost of the line it returns (core/pos_line_cost.php),
    // so the return comes off Cost as well as off Sales.
    $lineCostReady = posLineCostReady($pdo);
    $setLineCost   = $pdo->prepare($lineCostReady ? "UPDATE pos_sale_items SET unit_cost = ? WHERE sale_item_id = ?" : "SELECT 1");
    $bumpOrig = $pdo->prepare("UPDATE pos_sale_items
                                  SET returned_quantity = returned_quantity + ?, is_returned = IF(returned_quantity + ? >= quantity, 1, 0)
                                WHERE sale_item_id = ?");
    $restoreGlobal = $pdo->prepare("UPDATE products
                                       SET stock_quantity = stock_quantity + ?, current_stock = current_stock + ?
                                     WHERE product_id = ?");
    $restoreWh = $pdo->prepare("UPDATE product_stocks
                                   SET stock_quantity = IFNULL(stock_quantity,0) + ?
                                 WHERE product_id = ? AND warehouse_id = ?");

    $restock_cost = 0.0;   // IN-6: Σ(returned qty × product cost) for the COGS-reversal GL entry
    foreach ($toReturn as $iid => $rq) {
        $l   = $origLines[$iid];
        $q   = max((float)$l['quantity'], 1e-9);
        $pid = (int)$l['product_id'];
        $ln_tax   = round(((float)$l['tax_amount']      / $q) * $rq, 2);
        $ln_disc  = round(((float)$l['discount_amount'] / $q) * $rq, 2);
        $ln_total = round(((float)$l['line_total']      / $q) * $rq, 2);

        // Read BEFORE the batch links are reversed below.
        $origUnitCost = posLineUnitCostOrNull($pdo, (int)$iid);
        $insLine->execute([
            $return_id, $pid, $l['product_name'], $rq, (float)$l['unit_price'],
            (float)$l['tax_rate'], $ln_tax, (float)$l['discount_rate'], $ln_disc, $ln_total,
        ]);
        $retLineId = (int)$pdo->lastInsertId();
        if ($lineCostReady && $origUnitCost !== null) {
            $setLineCost->execute([$origUnitCost, $retLineId]);
        }
        $bumpOrig->execute([$rq, $rq, $iid]);

        if ((int)($l['is_service'] ?? 0) !== 1 && $pid > 0) {
            // Phase 23 (pos_upgrade_plan.md §8) — a combo line restores its
            // COMPONENTS, not itself. Known limitation: restock_cost (feeds
            // the COGS-reversal GL entry) is not computed for a combo return
            // — a combo product's own cost_price is typically untracked
            // (0), and summing component costs is a separate, larger change
            // to the same COGS logic Phase 18 already scoped narrowly;
            // documented here rather than guessed at.
            // 2026-11-11 — the cost that goes back is what the SALE charged for this line
            // (its batch cost, else the product cost — the same rule as posSaleCogs()), so the
            // returned part's profit cancels exactly; a combo line included.
            if (!empty($l['is_combo'])) {
                $restock_cost += round(posSaleLineUnitCost($pdo, (int)$iid) * $rq, 2);
                if ($warehouse_id !== null) {
                    reverseComboComponents($pdo, $pid, $rq, $warehouse_id, $project_id, $return_id, $return_receipt, $_SESSION['user_id']);
                }
            } else {
                $restoreGlobal->execute([$rq, $rq, $pid]);
                if ($warehouse_id !== null) $restoreWh->execute([$rq, $pid, $warehouse_id]);
                recordStockMovement($pdo, [
                    'product_id'       => $pid,
                    'warehouse_id'     => $warehouse_id,
                    'project_id'       => $project_id,
                    'movement_type'    => 'return_in',
                    'quantity'         => $rq,
                    'reference_id'     => $return_id,
                    'reference_type'   => 'pos_return',
                    'reference_number' => $return_receipt,
                    'created_by'       => $_SESSION['user_id'],
                    'notes'            => 'Return against POS Sale #' . $orig['receipt_number'] . ' — ' . $reason,
                ]);

                // Phase 17b (pos_upgrade_plan.md §8) — restore into the exact
                // batch(es) this line drew from, capped at the returned quantity
                // (a partial return only reverses that much, not the whole line).
                $restoredValue = 0.0;
                $restoredQty   = reverseFefoBatchConsumption($pdo, $iid, $rq, $restoredValue);

                // 2026-11-17 — the return is worth what the batches it went back into cost
                // (not the line's average), so the books' Inventory and the batches stay equal.
                // Any part with no batch link (sold before batches) keeps the line's own cost.
                $lineUnit = $origUnitCost ?? posSaleLineUnitCost($pdo, (int)$iid);
                $retUnit  = $restoredQty > 0.0001
                    ? ($restoredValue + max(0.0, $rq - $restoredQty) * $lineUnit) / $rq
                    : $lineUnit;
                $restock_cost += round($retUnit * $rq, 2);
                if ($lineCostReady && ($restoredQty > 0.0001 || $origUnitCost !== null)) {
                    $setLineCost->execute([round($retUnit, 4), $retLineId]);
                }

                // Phase 26 (pos_upgrade_plan.md §9) — restore up to $rq of the
                // serials this line sold back to in_stock. No-op for a
                // non-serial-tracked line (no pos_sale_item_serials rows).
                reverseSerialsForSaleItem($pdo, $iid, (int)round($rq));
            }
        }
    }

    // Refund cash drawer (cash refunds only, against the active shift) — only what is really paid back.
    if ($refund_method === 'cash' && $shift_id && $cash_back > 0.009) {
        $pdo->prepare("INSERT INTO cash_register_transactions
                          (shift_id, transaction_type, amount, payment_method, reference_number, sale_id, reason, created_by, created_at)
                       VALUES (?, 'refund', ?, 'cash', ?, ?, ?, ?, NOW())")
            ->execute([$shift_id, $cash_back, $return_receipt, $return_id, 'Return: ' . $reason, $_SESSION['user_id']]);
    }

    // The part that came off what the customer owed.
    if ($to_balance > 0.009) {
        $pdo->prepare("INSERT INTO pos_sale_payments (sale_id, amount, payment_method, reference, notes, received_by, created_at)
                       VALUES (?, ?, 'return_credit', ?, ?, ?, NOW())")
            ->execute([$original_sale_id, $to_balance, $return_receipt, 'Goods returned: ' . $reason, $_SESSION['user_id']]);
        $paidNow = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM pos_sale_payments WHERE sale_id = " . (int)$original_sale_id)->fetchColumn();
        $pdo->prepare("UPDATE pos_sales SET payment_status = ? WHERE sale_id = ?")
            ->execute([round((float)$orig['grand_total'] - $paidNow, 2) <= 0.01 ? 'paid' : 'partial', $original_sale_id]);
    }

    // Flip the original: fully returned across all lines → 'refunded', else 'partially_refunded'.
    $remaining = (float)$pdo->query("SELECT COALESCE(SUM(quantity - returned_quantity),0) FROM pos_sale_items WHERE sale_id = " . (int)$original_sale_id)->fetchColumn();
    $new_status = $remaining <= 0.0001 ? 'refunded' : 'partially_refunded';
    $pdo->prepare("UPDATE pos_sales SET sale_status = ?, updated_at = NOW() WHERE sale_id = ?")
        ->execute([$new_status, $original_sale_id]);

    // IN-6 (money.md): post the return contra to the canonical ledger —
    //   Dr Sales Returns (net) [+ Dr Output VAT] / Cr Cash/Bank   (the refund)
    //   Dr Inventory / Cr COGS                                    (restocked cost)
    // Best-effort: never fails the return; idempotent.
    $glPost = postPosReturn(
        $pdo, (int)$return_id, $refund_method, (float)$r_grand, (float)$r_tax,
        (float)$restock_cost, date('Y-m-d'), $return_receipt,
        $project_id !== null ? (int)$project_id : null, (int)$_SESSION['user_id'],
        (float)$to_balance   // this part credits Accounts Receivable instead of cash
    );
    if (empty($glPost['revenue'])) {
        logActivity($pdo, $_SESSION['user_id'], 'POS Return GL warning',
            "POS Return #$return_receipt (id $return_id) did NOT post to the ledger: " . ($glPost['reason'] ?: 'unknown'));
    }

    $pdo->commit();

    logActivity($pdo, $_SESSION['user_id'], "POS Return #{$return_receipt} against Sale #{$orig['receipt_number']} (" . number_format($r_grand, 2) . ")");
    logAudit($pdo, $_SESSION['user_id'], 'pos_return', [
        'entity_type' => 'pos_sale',
        'entity_id'   => $original_sale_id,
        'old_values'  => ['sale_status' => $orig['sale_status']],
        'new_values'  => ['sale_status' => $new_status, 'return_id' => $return_id, 'refund' => $r_grand,
                          'off_balance' => $to_balance, 'paid_back' => $cash_back],
    ]);

    echo json_encode([
        'success'        => true,
        'message'        => $to_balance > 0.009
            ? sprintf(t('Return processed. %1$s taken off what the customer owes; %2$s paid back.'), number_format($to_balance, 2), number_format($cash_back, 2))
            : sprintf(t('Return processed. Refund: %s'), number_format($r_grand, 2)),
        'return_id'      => $return_id,
        'receipt_number' => $return_receipt,
        'refund_total'   => $r_grand,
        'off_balance'    => $to_balance,
        'paid_back'      => $cash_back,
        'original_status'=> $new_status,
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('create_return: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
