<?php
// File: api/update_dn.php
// Updates a draft/review Delivery Note (inbound Record or outbound Create).
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/dn_attachment_helper.php';
header('Content-Type: application/json');

if (!isAuthenticated()) { echo json_encode(['success'=>false,'message'=>'Unauthorized']); exit; }

if (!canEdit('dn')) {
    http_response_code(403);
    echo json_encode(['success'=>false,'message'=>t('Access Denied: you do not have permission to edit delivery notes')]);
    exit;
}

try {
    $delivery_id  = intval($_POST['delivery_id'] ?? 0);

    // Phase C — block edits against DNs on projects not in user scope,
    // and verify the incoming project_id is also in user scope.
    if ($delivery_id) {
        assertScopeForRecord('deliveries', 'delivery_id', $delivery_id);
    }
    if (!empty($_POST['project_id']) && !userCan('project', (int)$_POST['project_id'])) {
        http_response_code(403);
        echo json_encode(['success'=>false,'message'=>t('Access denied: this project is not in your scope.')]);
        exit;
    }

    $party_type_raw = $_POST['party_type'] ?? 'supplier';
    $party_type   = in_array($party_type_raw, ['subcontractor', 'customer'], true) ? $party_type_raw : 'supplier';
    $party_id     = intval($_POST['party_id'] ?? 0);
    $project_id   = intval($_POST['project_id'] ?? 0);
    $warehouse_id = intval($_POST['warehouse_id'] ?? 0);
    $delivery_date    = trim($_POST['delivery_date']    ?? date('Y-m-d'));
    $contact_person   = trim($_POST['contact_person']   ?? '');
    $contact_phone    = trim($_POST['contact_phone']    ?? '');
    $delivery_address = trim($_POST['delivery_address'] ?? '');
    $notes            = trim($_POST['notes']            ?? '');
    $vehicle_number   = trim($_POST['vehicle_number']   ?? '');
    $driver_name      = trim($_POST['driver_name']      ?? '');
    $shipping_method  = trim($_POST['shipping_method']  ?? '');
    $manual_dn        = trim($_POST['dn_number']        ?? '');
    $items            = json_decode($_POST['items'] ?? '[]', true);
    $purchase_order_id = intval($_POST['purchase_order_id'] ?? 0) ?: null;
    $customer_lpo_id  = intval($_POST['customer_lpo_id'] ?? 0) ?: null;
    $user_id          = $_SESSION['user_id'];

    $party_label = $party_type === 'subcontractor' ? t('Sub-contractor') : ($party_type === 'customer' ? t('Customer') : t('Supplier'));
    if ($delivery_id <= 0)  throw new Exception(t('DN ID is required.'));
    if ($warehouse_id <= 0) throw new Exception(isShopLabel() ? t('Shop is required.') : t('Warehouse is required.'));
    if ($party_id <= 0) {
        throw new Exception(strtr(t('{0} is required.'), ['{0}' => $party_label]));
    }
    if (empty($items)) throw new Exception(t('At least one item is required.'));

    // Check DN exists and is still editable
    $stmt = $pdo->prepare("SELECT * FROM deliveries WHERE delivery_id = ?");
    $stmt->execute([$delivery_id]);
    $dn = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$dn) throw new Exception(t('Delivery Note not found.'));
    if ($dn['status'] === 'approved') throw new Exception(t('Cannot edit an approved Delivery Note.'));

    $dn_type = $dn['dn_type'] ?? 'inbound';

    // Record DN keeps a hand-written supplier number
    if ($dn_type === 'inbound' && $manual_dn === '') {
        throw new Exception(t('Please enter the supplier\'s Delivery Note number.'));
    }

    // Validate the counterparty
    if ($party_type === 'subcontractor') {
        $chk = $pdo->prepare("SELECT supplier_id FROM sub_contractors WHERE supplier_id = ? AND status = 'active'");
    } elseif ($party_type === 'customer') {
        $chk = $pdo->prepare("SELECT customer_id FROM customers WHERE customer_id = ? AND status = 'active'");
    } else {
        $chk = $pdo->prepare("SELECT supplier_id FROM suppliers WHERE supplier_id = ? AND status = 'active'");
    }
    $chk->execute([$party_id]);
    if (!$chk->fetch()) {
        throw new Exception(strtr(t('Invalid or inactive {0}.'), ['{0}' => strtolower($party_label)]));
    }

    // Validate items
    foreach ($items as &$item) {
        $item['product_id'] = intval($item['product_id']);
        $item['quantity']   = floatval($item['quantity']);
        if ($item['product_id'] <= 0) throw new Exception(t('Invalid product.'));
        if ($item['quantity'] <= 0)   throw new Exception(t('Quantity must be > 0.'));
        $item['unit'] = $item['unit'] ?? 'pcs';
    }
    unset($item);

    $att_pairs = dn_collect_attachment_pairs();

    $supplier_id      = ($party_type === 'supplier')      ? $party_id : null;
    $subcontractor_id = ($party_type === 'subcontractor') ? $party_id : null;
    $customer_id      = ($party_type === 'customer')      ? $party_id : null;
    // Inbound keeps the supplier's own hand-written number untouched; outbound
    // re-codes its system number to the company format on edit (DN doesn't post to GL).
    if ($dn_type === 'inbound') {
        $dn_number = $manual_dn;
    } else {
        require_once __DIR__ . '/../core/code_generator.php';
        $dn_number = codeForEdit($pdo, 'DN', (string)($dn['dn_number'] ?: $dn['delivery_number']), 'DN-[0-9].*', 'deliveries', (int)$delivery_id);
    }

    $pdo->beginTransaction();

    // 1. Update DN header
    $pdo->prepare("
        UPDATE deliveries
        SET dn_number=?, party_type=?, supplier_id=?, subcontractor_id=?, customer_id=?,
            delivery_date=?, contact_person=?, contact_phone=?, delivery_address=?, notes=?,
            vehicle_number=?, driver_name=?, shipping_method=?,
            warehouse_id=?, project_id=?, purchase_order_id=?, customer_lpo_id=?, updated_by=?
        WHERE delivery_id=?
    ")->execute([
        $dn_number, $party_type, $supplier_id, $subcontractor_id, $customer_id,
        $delivery_date, $contact_person ?: null, $contact_phone ?: null, $delivery_address ?: null, $notes ?: null,
        $vehicle_number ?: null, $driver_name ?: null, $shipping_method ?: null,
        $warehouse_id, $project_id ?: null, $purchase_order_id, $customer_lpo_id, $user_id, $delivery_id,
    ]);

    // 2. Replace items
    $pdo->prepare("DELETE FROM delivery_items WHERE delivery_id = ?")->execute([$delivery_id]);
    $item_stmt = $pdo->prepare("
        INSERT INTO delivery_items (delivery_id, product_id, product_name, sku, quantity_delivered, unit, `condition`)
        SELECT ?, p.product_id, p.product_name, p.sku, ?, ?, ?
        FROM products p WHERE p.product_id = ?
    ");
    foreach ($items as $item) {
        $cond = in_array($item['condition'] ?? 'good', ['good','damaged','expired'], true) ? ($item['condition'] ?? 'good') : 'good';
        $item_stmt->execute([$delivery_id, $item['quantity'], $item['unit'], $cond, $item['product_id']]);
    }

    // 3. Append any newly uploaded attachments (existing ones kept; removed via delete_dn_attachment.php)
    if ($dn_type === 'inbound' && !empty($att_pairs)) {
        dn_save_attachments($pdo, $delivery_id, $att_pairs, $user_id, $project_id ?: null);
    }

    logActivity($pdo, $user_id, 'Edit delivery note', "User edited delivery note: " . ($dn['dn_number'] ?: $dn['delivery_number']) . " (ID $delivery_id)");
    $pdo->commit();

    echo json_encode(['success' => true, 'message' => t('Delivery Note updated successfully.'), 'delivery_id' => $delivery_id]);

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
