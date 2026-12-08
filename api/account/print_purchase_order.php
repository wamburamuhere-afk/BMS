<?php
error_reporting(0);
ini_set('display_errors', 0);
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/permissions.php';
require_once __DIR__ . '/../../core/workflow.php';

if (isset($_SESSION['user_lang'])) {
    loadLanguage($_SESSION['user_lang']);
}

if (!isAuthenticated()) die(t('Unauthorized'));

$order_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
assertScopeForRecordHtml('purchase_orders', 'purchase_order_id', $order_id);

global $pdo;
$stmt = $pdo->prepare("
    SELECT po.*, s.supplier_name, s.company_name, s.address as s_address,
           s.postal_address as s_postal_address,
           s.postal_code as s_postal_code, s.city as s_city, s.state as s_state, s.country as s_country,
           s.phone as s_phone, s.email as s_email,
           s.tax_id as s_tin, s.vat_number as s_vrn,
           u.username, u.first_name AS creator_first, u.last_name AS creator_last,
           COALESCE(u.user_role, u.role) AS creator_role,
           pr.project_name, pr.contract_number as project_contract_no, w.warehouse_name,
           po.prepared_by_name, po.prepared_by_role,
           po.reviewed_by_name, po.reviewed_by_role, po.reviewed_at,
           po.approved_by_name, po.approved_by_role, po.approved_at
    FROM purchase_orders po
    LEFT JOIN suppliers s ON po.supplier_id = s.supplier_id
    LEFT JOIN users u ON po.created_by = u.user_id
    LEFT JOIN projects pr ON po.project_id = pr.project_id
    LEFT JOIN warehouses w ON po.warehouse_id = w.warehouse_id
    WHERE po.purchase_order_id = ?
");
$stmt->execute([$order_id]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$order) die(t('Order not found'));

$stmtItems = $pdo->prepare("
    SELECT poi.*, p.product_name, p.sku, p.unit
    FROM purchase_order_items poi
    LEFT JOIN products p ON poi.product_id = p.product_id
    WHERE poi.purchase_order_id = ?
");
$stmtItems->execute([$order_id]);
$items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

$currency = $order['currency'] ?? bmsCompanyCurrency();
$order['expected_delivery_date'] = $order['expected_delivery_date'] ?? $order['expected_date'] ?? null;
$order['subtotal']        = $order['subtotal']        ?? $order['total_amount'] ?? 0;
$order['tax_amount']      = $order['tax_amount']      ?? 0;
$order['shipping_cost']   = $order['shipping_cost']   ?? 0;
$order['grand_total']     = $order['grand_total']     ?? 0;
$order['notes']           = $order['notes']           ?? '';
$order['terms_conditions']= $order['terms_conditions']?? '';

// ── Three-approval workflow data for signature row + DRAFT watermark ──
$wf_status  = $order['status'] ?? 'pending';
$po_id      = $order['purchase_order_id'] ?? 0;
$wf_sigs    = $po_id ? getWorkflowSignatures($pdo, 'purchase_order', $po_id) : [];

$po_creator_name = trim(($order['creator_first'] ?? '') . ' ' . ($order['creator_last'] ?? ''))
                   ?: ($order['username'] ?? '')
                   ?: ($order['prepared_by_name'] ?? '');
$po_creator_role = $order['creator_role'] ?: ($order['prepared_by_role'] ?? '');

$wf = [
    'created_by_name'   => $po_creator_name,
    'created_by_role'   => $po_creator_role,
    'reviewed_by_name'  => $order['reviewed_by_name'] ?? '',
    'reviewed_by_role'  => $order['reviewed_by_role'] ?? '',
    'approved_by_name'  => $order['approved_by_name'] ?? '',
    'approved_by_role'  => $order['approved_by_role'] ?? '',
    'created_sig_path'  => $wf_sigs['created']['sig_path']   ?? null,
    'created_signed_at' => $wf_sigs['created']['signed_at']  ?? null,
    'reviewed_sig_path'  => $wf_sigs['reviewed']['sig_path']  ?? null,
    'reviewed_signed_at' => $wf_sigs['reviewed']['signed_at'] ?? null,
    'approved_sig_path'  => $wf_sigs['approved']['sig_path']  ?? null,
    'approved_signed_at' => $wf_sigs['approved']['signed_at'] ?? null,
    '__include_css'      => true,
];


$comp = ['name'=>'Business Management System','email'=>'','phone'=>'','address'=>'','postal_address'=>'','website'=>'','tin'=>'','vrn'=>'','logo'=>''];
try {
    $stmtC = $pdo->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'company_%'");
    $stmtC->execute();
    while ($r = $stmtC->fetch(PDO::FETCH_ASSOC)) {
        $k = str_replace('company_', '', $r['setting_key']);
        if ($k === 'physical_address') $comp['address'] = $r['setting_value'];
        elseif ($k === 'logo')         $comp['logo']    = $r['setting_value'];
        else                           $comp[$k]        = $r['setting_value'];
    }
} catch (Exception $e) {}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?= t('Purchase Order') ?> #<?= htmlspecialchars($order['order_number']) ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            font-size: 12px;
            color: #1a252f;
            line-height: 1.5;
            padding: 20px 20px 0 20px;
            background: #fff;
        }

        /* ── HEADER ── */
        .header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 28px;
            padding-bottom: 18px;
            border-bottom: 3px solid #3498db;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .company-info { flex: 1; padding-right: 20px; }
        .company-info h1 {
            color: #0d6efd;
            font-size: 22px;
            font-weight: 800;
            text-transform: uppercase;
            margin: 0 0 10px 0;
            letter-spacing: 0.5px;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .company-addr-row {
            display: flex;
            align-items: flex-start;
            gap: 14px;
        }
        .company-addr-row img {
            max-height: 60px;
            width: auto;
            flex-shrink: 0;
            object-fit: contain;
        }
        .company-addr-info p {
            margin: 2px 0;
            color: #1a252f;
            font-size: 11px;
            font-weight: 500;
        }

        /* ── PO TITLE BOX ── */
        .po-title {
            text-align: right;
            background: #3498db;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
            padding: 16px 22px;
            border-radius: 8px;
            min-width: 195px;
        }
        .po-title h2 {
            margin: 0 0 10px 0;
            color: #fff;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 1px;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .po-title p {
            margin: 4px 0;
            font-size: 12px;
            color: #fff;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .po-title strong { font-weight: 600; }

        /* ── INFO BOXES ── */
        .details-grid {
            display: flex;
            justify-content: space-between;
            margin-bottom: 24px;
            gap: 14px;
        }
        .box {
            width: 48%;
            background: #f4f6f8;
            padding: 14px 16px;
            border-radius: 6px;
            border-left: 4px solid #3498db;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .box h3 {
            font-size: 11px;
            color: #1a252f;
            padding-bottom: 7px;
            margin-bottom: 10px;
            border-bottom: 1.5px solid #3498db;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .box p { margin: 3px 0; color: #1a252f; font-size: 11.5px; }
        .box strong { color: #1a252f; font-weight: 600; }

        /* ── ITEMS TABLE ── */
        table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
        th {
            background: #34495e;
            color: #fff;
            font-weight: 600;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            padding: 9px 10px;
            text-align: left;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        tbody tr {
            border-bottom: 1px solid #e4e8ec;
        }
        tbody tr:nth-child(even) {
            background: #f9fafb;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        tbody tr:last-child { border-bottom: 2px solid #3498db; }
        tbody tr td {
            height: 0.75cm;
            padding: 2px 10px;
            vertical-align: middle;
            font-size: 13px;
            line-height: 1.6;
            color: #1a252f;
        }
        .text-right  { text-align: right;  }
        .text-center { text-align: center; }
        .fw-bold     { font-weight: 700;   }

        /* ── TOTALS ── */
        .totals {
            float: right;
            width: 310px;
            background: #f4f6f8;
            padding: 14px 18px;
            border-radius: 6px;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .totals-row {
            display: flex;
            justify-content: space-between;
            padding: 5px 0;
            font-size: 12px;
            color: #1a252f;
            border-bottom: 1px solid #e4e8ec;
        }
        .totals-row:last-child { border-bottom: none; }
        .totals-row.grand-total {
            border-top: 2px solid #3498db;
            border-bottom: none;
            margin-top: 8px;
            padding-top: 10px;
            font-size: 14px;
            font-weight: 700;
            color: #1a252f;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }

        /* ── NOTES ── */
        .notes-section { clear: both; padding-top: 22px; margin-top: 14px; }
        .notes-section > div {
            background: #f4f6f8;
            padding: 12px 14px;
            border-radius: 6px;
            margin-bottom: 10px;
            border-left: 3px solid #3498db;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .notes-section strong {
            color: #1a252f;
            display: block;
            margin-bottom: 5px;
            font-size: 11.5px;
            font-weight: 700;
        }
        .notes-section p { color: #1a252f; font-size: 11px; }

        /* ── SIGNATURE ── */
        .signature-box {
            margin-top: 46px;
            display: flex;
            justify-content: space-around;
            gap: 40px;
        }
        .signature-line {
            width: 210px;
            padding-top: 7px;
            text-align: center;
            font-size: 11px;
            color: #1a252f;
            font-weight: 600;
        }
        .signature-line small {
            display: block;
            margin-top: 4px;
            font-size: 10px;
            font-weight: 400;
            color: #495057;
        }

        @page { margin: 10mm 8mm 16mm 8mm; }
        @media print {
            .no-print { display: none !important; }
            body { margin: 0 !important; }
            .box, .totals, .notes-section > div { box-shadow: none; border: 1px solid #e0e0e0; }
        }
    </style>
    <?php require_once ROOT_DIR . '/includes/print_footer_css.php'; ?>
    <?php require_once ROOT_DIR . '/includes/print_autofit.php'; ?>
</head>
<body onload="bmsAutoFitPrint()">

    <div class="no-print" style="margin-bottom:20px; display:flex; gap:8px;">
        <button onclick="window.print()" style="padding:6px 16px; cursor:pointer;"><?= t('Print') ?></button>
        <button onclick="window.close()" style="padding:6px 16px; cursor:pointer;"><?= t('Close') ?></button>
    </div>


    <div class="print-scale-wrapper">
    <!-- HEADER -->
    <div class="header">
        <div class="company-info">
            <h1><?= htmlspecialchars($comp['name']) ?></h1>
            <div class="company-addr-row">
                <?php if (!empty($comp['logo'])): ?>
                <img src="<?= htmlspecialchars('../../' . $comp['logo']) ?>" alt="<?= htmlspecialchars(t('Logo')) ?>">
                <?php endif; ?>
                <div class="company-addr-info">
                    <?php if (!empty($comp['address'])): ?>
                    <p><?= htmlspecialchars($comp['address']) ?></p>
                    <?php endif; ?>
                    <?php if (!empty($comp['postal_address'])): ?>
                    <p><?= htmlspecialchars($comp['postal_address']) ?></p>
                    <?php endif; ?>
                    <?php if (!empty($comp['phone'])): ?>
                    <p><?= t('Phone:') ?> <?= htmlspecialchars($comp['phone']) ?></p>
                    <?php endif; ?>
                    <?php
                    $we = [];
                    if (!empty($comp['website'])) $we[] = t('Web:')   . ' ' . htmlspecialchars($comp['website']);
                    if (!empty($comp['email']))   $we[] = t('Email:') . ' ' . htmlspecialchars($comp['email']);
                    if ($we): ?>
                    <p><?= implode(' | ', $we) ?></p>
                    <?php endif; ?>
                    <?php
                    $tv = [];
                    if (!empty($comp['tin'])) $tv[] = t('TIN:') . ' ' . htmlspecialchars($comp['tin']);
                    if (!empty($comp['vrn'])) $tv[] = t('VRN:') . ' ' . htmlspecialchars($comp['vrn']);
                    if ($tv): ?>
                    <p><?= implode(' | ', $tv) ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="po-title">
            <h2><?= t('PURCHASE ORDER') ?></h2>
            <p><strong><?= t('PO #:') ?></strong> <?= htmlspecialchars($order['order_number']) ?></p>
            <p><strong><?= t('Date:') ?></strong> <?= date('d M Y', strtotime($order['order_date'])) ?></p>
            <p><strong><?= t('Status:') ?></strong> <?= strtoupper($order['status']) ?></p>
        </div>
    </div>

    <!-- VENDOR + ORDER INFO -->
    <div class="details-grid">
        <div class="box">
            <h3><?= t('Vendor') ?></h3>
            <p><strong><?= htmlspecialchars($order['supplier_name']) ?></strong></p>
            <?php if (!empty($order['company_name'])): ?>
            <p><?= htmlspecialchars($order['company_name']) ?></p>
            <?php endif; ?>
            

            <?php if (!empty($order['s_postal_address'])): ?>
            <p><strong></strong> <?= htmlspecialchars($order['s_postal_address']) ?><?= !empty($order['s_postal_code']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['s_address'])): ?>
            <p><?= htmlspecialchars($order['s_address']) ?></p>
            <?php endif; ?>

            <!-- <?php 
            $location = array_filter([$order['s_city'] ?? '', $order['s_state'] ?? '', $order['s_country'] ?? '']);
            if ($location): ?>
            <p><?= htmlspecialchars(implode(', ', $location)) ?></p>
            <?php endif; ?> -->
            <?php if (!empty($order['s_phone'])): ?>
            <p><?= htmlspecialchars($order['s_phone']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['s_email'])): ?>
            <p><?= htmlspecialchars($order['s_email']) ?></p>
            <?php endif; ?>
            <?php
            $s_tv = [];
            if (!empty($order['s_tin'])) $s_tv[] = t('TIN:') . ' ' . htmlspecialchars($order['s_tin']);
            if (!empty($order['s_vrn'])) $s_tv[] = t('VRN:') . ' ' . htmlspecialchars($order['s_vrn']);
            if ($s_tv): ?>
            <p><?= implode(' | ', $s_tv) ?></p>
            <?php endif; ?>
        </div>
        <div class="box">
            <h3><?= t('Order Information') ?></h3>
            <p><strong><?= t('Expected Delivery:') ?></strong> <?= !empty($order['expected_delivery_date']) ? date('d M Y', strtotime($order['expected_delivery_date'])) : t('Not specified') ?></p>
            <?php if (!empty($order['supplier_quote_ref'])): ?>
            <p><strong><?= t('Quote Ref:') ?></strong> <?= htmlspecialchars($order['supplier_quote_ref']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['project_contract_no'])): ?>
            <p><strong><?= t('Contract No:') ?></strong> <?= htmlspecialchars($order['project_contract_no']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['project_name'])): ?>
            <p><strong><?= t('Project:') ?></strong> <?= htmlspecialchars($order['project_name']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['warehouse_name'])): ?>
            <p><strong><?= wLabel('Warehouse:', 'Shop:') ?></strong> <?= htmlspecialchars($order['warehouse_name']) ?></p>
            <?php endif; ?>
            <p><strong><?= t('Created By:') ?></strong> <?= htmlspecialchars($order['username'] ?? t('N/A')) ?></p>
        </div>
    </div>

    <!-- ITEMS TABLE -->
    <table>
        <thead>
            <tr>
                <th class="text-center" style="width:38px;"><?= t('S/NO') ?></th>
                <th class="text-center" style="width:100px;"><?= t('Product Code') ?></th>
                <th class="text-center"><?= t('Item / Description') ?></th>
                <th class="text-right" style="width:80px;"><?= t('Qty') ?></th>
                <th class="text-right" style="width:105px;"><?= t('Unit Price') ?></th>
                <th class="text-right" style="width:115px;"><?= sprintf(t('Total (%s)'), $currency) ?></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $i => $item):
                $lineTotal = floatval($item['quantity']) * floatval($item['unit_price']);
                $unit = !empty($item['unit']) ? ' ' . htmlspecialchars($item['unit']) : '';
            ?>
            <tr>
                <td class="text-center"><?= $i + 1 ?></td>
                <td class="text-center"><?= !empty($item['sku']) ? htmlspecialchars($item['sku']) : '—' ?></td>
                <td><?= htmlspecialchars($item['product_name'] ?? $item['item_name'] ?? t('Unknown Product')) ?></td>
                <td class="text-right"><?= floatval($item['quantity']) ?><?= $unit ?></td>
                <td class="text-right"><?= number_format($item['unit_price'], 2) ?></td>
                <td class="text-right fw-bold"><?= number_format($lineTotal, 2) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <!-- TOTALS -->
    <div class="totals">
        <div class="totals-row">
            <span><?= t('Subtotal:') ?></span>
            <span><?= $currency ?> <?= number_format($order['subtotal'], 2) ?></span>
        </div>
        <div class="totals-row">
            <span><?= t('VAT (18%):') ?></span>
            <span><?= $currency ?> <?= number_format($order['tax_amount'], 2) ?></span>
        </div>
        <div class="totals-row">
            <span><?= t('Shipping:') ?></span>
            <span><?= $currency ?> <?= number_format($order['shipping_cost'], 2) ?></span>
        </div>
        <div class="totals-row grand-total">
            <span><?= t('GRAND TOTAL:') ?></span>
            <span><?= $currency ?> <?= number_format($order['grand_total'], 2) ?></span>
        </div>
    </div>

    <!-- NOTES + TERMS -->
    <div class="notes-section">
        <?php if (!empty($order['notes'])): ?>
        <div>
            <strong><?= t('Internal Notes:') ?></strong>
            <p><?= nl2br(htmlspecialchars($order['notes'])) ?></p>
        </div>
        <?php endif; ?>
        <?php if (!empty($order['terms_conditions'])): ?>
        <div>
            <strong><?= t('Terms & Conditions:') ?></strong>
            <p><?= nl2br(htmlspecialchars($order['terms_conditions'])) ?></p>
        </div>
        <?php endif; ?>
    </div>

    <!-- DRAFT WATERMARK (position:fixed, does not affect flow; only when status !== 'approved') -->
    <?php require ROOT_DIR . '/includes/workflow_draft_watermark.php'; ?>

    <!-- SIGNATURE / AUTHORIZATION — three_approval.md §6.3 canonical block.
         clear: both restores the float clearance that the previous table-style
         signature relied on (.totals is float:right above), so the signature
         row sits cleanly below all preceding content and well above the shared
         print footer (see includes/print_footer_html.php). -->
    <div style="clear: both;">
        <?php require ROOT_DIR . '/includes/workflow_signature_row.php'; ?>
    </div>
    </div>


    <?php require_once ROOT_DIR . '/includes/print_footer_html.php'; ?>

</body>
</html>
