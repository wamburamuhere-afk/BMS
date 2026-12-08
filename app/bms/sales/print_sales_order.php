<?php
// File: app/bms/sales/print_sales_order.php
error_reporting(0);
ini_set('display_errors', 0);
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/permissions.php';
require_once __DIR__ . '/../../../core/workflow.php';

if (!isAuthenticated()) die(t("Unauthorized"));

// Phase 5a — print pages get a canView gate (admin auto-bypass)
if (!canView('sales_orders')) die(t("Access Denied"));

$sales_order_id = isset($_GET['id']) ? intval($_GET['id']) : 0;
if ($sales_order_id <= 0) die(t("Invalid Order ID"));

// Phase C — block printing sales orders on projects not in user scope (HTML-safe)
assertScopeForRecordHtml('sales_orders', 'sales_order_id', $sales_order_id);

global $pdo;

try {
    // Fetch order details
    $stmt = $pdo->prepare("
        SELECT
            so.*,
            c.customer_name,
            c.company_name,
            c.email as c_email,
            c.phone as c_phone,
            c.address as c_address,
            c.postal_address as c_postal_address,
            c.tax_id as c_tin,
            c.vat_number as c_vrn,
            u.username as salesperson_name,
            u_creator.first_name as creator_first,
            u_creator.last_name  as creator_last,
            u_creator.username   as creator_username,
            COALESCE(u_creator.user_role, u_creator.role) as creator_role,
            pr.project_name,
            pr.contract_number as project_contract_no,
            w.warehouse_name,
            so.reviewed_by_name, so.reviewed_by_role, so.reviewed_at,
            so.approved_by_name, so.approved_by_role, so.approved_at
        FROM sales_orders so
        LEFT JOIN customers c ON so.customer_id = c.customer_id
        LEFT JOIN users u ON so.salesperson_id = u.user_id
        LEFT JOIN users u_creator ON so.created_by = u_creator.user_id
        LEFT JOIN projects pr ON so.project_id = pr.project_id
        LEFT JOIN warehouses w ON so.warehouse_id = w.warehouse_id
        WHERE so.sales_order_id = ? AND (so.is_quote = 0 OR so.is_quote IS NULL)
    ");
    $stmt->execute([$sales_order_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) die(t("Order not found"));

    // Log Activity
    $type_label = ($order['is_quote'] == 1) ? t('Quotation') : t('Sales Order');
    $action = "Print $type_label";
    $user_name = $_SESSION['username'] ?? t('User');
    $description = "$user_name printed $type_label #{$order['order_number']}";
    logActivity($pdo, $_SESSION['user_id'], $action, $description);

    // Fetch items
    $stmtItems = $pdo->prepare("
        SELECT soi.*, p.product_name, p.sku, p.unit, p.is_service AS svc_is_service, p.description AS svc_description
        FROM sales_order_items soi
        LEFT JOIN products p ON soi.product_id = p.product_id
        WHERE soi.order_id = ?
    ");
    $stmtItems->execute([$sales_order_id]);
    $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);
    // Every line a service = created with the Service switch on: print Service Name + Description, no Product Code.
    $svcLayout = !empty($items) && !array_filter($items, fn($r) => (int)($r['svc_is_service'] ?? 0) !== 1);
} catch (PDOException $e) {
    die(t("Database Error: ") . $e->getMessage());
} catch (Exception $e) {
    die(t("Error: ") . $e->getMessage());
}

$is_quote    = ($order['is_quote'] ?? 0) == 1;
$doc_title   = $is_quote ? 'QUOTATION' : 'SALES ORDER';
$doc_label   = $is_quote ? 'Quote #:' : 'SO #:';
$date_label  = $is_quote ? t('Quote Date:') : t('Order Date:');
$currency    = $order['currency'] ?? bmsCompanyCurrency();

// ── Three-approval workflow data for signature row + DRAFT watermark ──
$wf_status = $order['status'] ?? 'pending';
$creator_name = trim(($order['creator_first'] ?? '') . ' ' . ($order['creator_last'] ?? ''));
if ($creator_name === '') $creator_name = trim($order['creator_username'] ?? '');
if ($creator_name === '') $creator_name = $order['salesperson_name'] ?? '';
$creator_role = trim($order['creator_role'] ?? '');
$wf_sigs = $sales_order_id ? getWorkflowSignatures($pdo, 'sales_order', $sales_order_id) : [];
$wf = [
    'created_by_name'    => $creator_name,
    'created_by_role'    => $creator_role,
    'reviewed_by_name'   => $order['reviewed_by_name'] ?? '',
    'reviewed_by_role'   => $order['reviewed_by_role'] ?? '',
    'approved_by_name'   => $order['approved_by_name'] ?? '',
    'approved_by_role'   => $order['approved_by_role'] ?? '',
    'created_sig_path'   => $wf_sigs['created']['sig_path']   ?? null,
    'created_signed_at'  => $wf_sigs['created']['signed_at']  ?? null,
    'reviewed_sig_path'  => $wf_sigs['reviewed']['sig_path']  ?? null,
    'reviewed_signed_at' => $wf_sigs['reviewed']['signed_at'] ?? null,
    'approved_sig_path'  => $wf_sigs['approved']['sig_path']  ?? null,
    'approved_signed_at' => $wf_sigs['approved']['signed_at'] ?? null,
    '__include_css'      => true,
];

$order['subtotal']      = $order['subtotal']      ?? $order['total_amount'] ?? 0;
$order['tax_amount']    = $order['tax_amount']    ?? 0;
$order['discount_amount'] = $order['discount_amount'] ?? 0;
$order['shipping_cost'] = $order['shipping_cost'] ?? 0;
$order['grand_total']   = $order['grand_total']   ?? 0;

// Company Settings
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
    <title><?= $doc_title ?> #<?= htmlspecialchars($order['order_number']) ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            font-size: 12px;
            color: #1a252f;
            line-height: 1.5;
            padding: 0 20px 0 20px;
            background: #fff;
        }

        /* ── HEADER ── */
        .header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 14px;
            padding-bottom: 10px;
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
            margin: 0 0 6px 0;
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
            margin: 1px 0;
            color: #1a252f;
            font-size: 11px;
            font-weight: 500;
        }

        /* ── TITLE BOX ── */
        .doc-title-box {
            text-align: right;
            background: #3498db;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
            padding: 10px 22px;
            border-radius: 8px;
            min-width: 220px;
        }
        .doc-title-box h2 {
            margin: 0 0 6px 0;
            color: #fff;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 1px;
            text-transform: uppercase;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .doc-title-box p {
            margin: 2px 0;
            font-size: 12px;
            color: #fff;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .doc-title-box strong { font-weight: 600; }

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
        /* Service description: compact so long text takes fewer lines (service layout only) */
        tbody tr td.svc-desc { font-size: 11px; line-height: 1.35; }
        .text-right  { text-align: right;  }
        .text-center { text-align: center; }
        .fw-bold     { font-weight: 700;   }

        /* ── TOTALS ── */
        .totals {
            width: 310px;
            min-width: 260px;
            flex-shrink: 0;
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

        /* .signature-box / .signature-line CSS lives in workflow_signature_row.php (canonical) */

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
        <button onclick="window.print()" style="padding:6px 16px; cursor:pointer; font-weight:600; background:#f8f9fa; border:1px solid #dee2e6; border-radius:4px;"><?= htmlspecialchars(t('Print Document')) ?></button>
        <button onclick="window.close()" style="padding:6px 16px; cursor:pointer; font-weight:600; background:#fff; border:1px solid #dee2e6; border-radius:4px;"><?= htmlspecialchars(t('Close Tab')) ?></button>
    </div>


    <div class="print-scale-wrapper">
    <!-- HEADER -->
    <div class="header">
        <div class="company-info">
            <h1><?= htmlspecialchars($comp['name']) ?></h1>
            <div class="company-addr-row">
                <?php if (!empty($comp['logo'])): ?>
                <img src="<?= htmlspecialchars('../../../' . $comp['logo']) ?>" alt="<?= htmlspecialchars(t('Logo')) ?>">
                <?php endif; ?>
                <div class="company-addr-info">
                    <?php if (!empty($comp['address'])): ?>
                    <p><?= htmlspecialchars($comp['address']) ?></p>
                    <?php endif; ?>
                    <?php if (!empty($comp['postal_address'])): ?>
                    <p><?= htmlspecialchars(t('P.O. Box')) ?> <?= htmlspecialchars($comp['postal_address']) ?></p>
                    <?php endif; ?>
                    <?php if (!empty($comp['phone'])): ?>
                    <p><?= htmlspecialchars(t('Phone:')) ?> <?= htmlspecialchars($comp['phone']) ?></p>
                    <?php endif; ?>
                    <?php
                    $we = [];
                    if (!empty($comp['website'])) $we[] = 'Web: '   . htmlspecialchars($comp['website']);
                    if (!empty($comp['email']))   $we[] = 'Email: ' . htmlspecialchars($comp['email']);
                    if ($we): ?>
                    <p><?= implode(' | ', $we) ?></p>
                    <?php endif; ?>
                    <?php
                    $tv = [];
                    if (!empty($comp['tin'])) $tv[] = 'TIN: ' . htmlspecialchars($comp['tin']);
                    if (!empty($comp['vrn'])) $tv[] = 'VRN: ' . htmlspecialchars($comp['vrn']);
                    if ($tv): ?>
                    <p><?= implode(' | ', $tv) ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="doc-title-box">
            <h2><?= $doc_title ?></h2>
            <p><strong><?= $doc_label ?></strong> <?= htmlspecialchars($order['order_number']) ?></p>
            <p><strong><?= $date_label ?></strong> <?= date('d M Y', strtotime($order['order_date'])) ?></p>
            <?php if ($is_quote && !empty($order['quote_valid_until'])): ?>
            <p><strong><?= htmlspecialchars(t('Valid Until:')) ?></strong> <?= date('d M Y', strtotime($order['quote_valid_until'])) ?></p>
            <?php endif; ?>
            <p><strong><?= htmlspecialchars(t('Status:')) ?></strong> <?= strtoupper($order['status']) ?></p>
        </div>
    </div>

    <!-- CUSTOMER + ORDER INFO -->
    <div class="details-grid">
        <div class="box">
            <h3><?= htmlspecialchars(t('Customer')) ?></h3>
            <p><strong><?= caseFormat($order['customer_name']) ?></strong></p>
            <?php if (!empty($order['company_name'])): ?>
            <p><?= caseFormat($order['company_name']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['c_postal_address'])): ?>
            <p><?= htmlspecialchars(t('P.O. Box')) ?> <?= htmlspecialchars($order['c_postal_address']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['c_address'])): ?>
            <p><?= htmlspecialchars($order['c_address']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['c_phone'])): ?>
            <p><?= htmlspecialchars($order['c_phone']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['c_email'])): ?>
            <p><?= htmlspecialchars($order['c_email']) ?></p>
            <?php endif; ?>
            <?php
            $c_tv = [];
            if (!empty($order['c_tin'])) $c_tv[] = 'TIN: ' . htmlspecialchars($order['c_tin']);
            if (!empty($order['c_vrn'])) $c_tv[] = 'VRN: ' . htmlspecialchars($order['c_vrn']);
            if ($c_tv): ?>
            <p><?= implode(' | ', $c_tv) ?></p>
            <?php endif; ?>
        </div>
        <div class="box">
            <h3><?= htmlspecialchars(t('Order Information')) ?></h3>
            <?php if (!empty($order['project_contract_no'])): ?>
            <p><strong><?= htmlspecialchars(t('Contract No:')) ?></strong> <?= htmlspecialchars($order['project_contract_no']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['project_name'])): ?>
            <p><strong><?= htmlspecialchars(t('Project:')) ?></strong> <?= htmlspecialchars($order['project_name']) ?></p>
            <?php endif; ?>
            <?php if (!empty($order['warehouse_name'])): ?>
            <p><strong><?= wLabel('Warehouse:', 'Shop:') ?></strong> <?= caseFormat($order['warehouse_name']) ?></p>
            <?php endif; ?>
            <p><strong><?= htmlspecialchars(t('Salesperson:')) ?></strong> <?= !empty($order['salesperson_name']) ? caseFormat($order['salesperson_name']) : 'N/A' ?></p>
            <p><strong><?= htmlspecialchars(t('Prepared By:')) ?></strong> <?= htmlspecialchars(trim(($order['creator_first'] ?? '') . ' ' . ($order['creator_last'] ?? '')) ?: t('System')) ?></p>
        </div>
    </div>

    <!-- ITEMS TABLE -->
    <table>
        <thead>
            <tr>
                <th class="text-center" style="width:38px;"><?= htmlspecialchars(t('S/NO')) ?></th>
                <?php if ($svcLayout): ?>
                <th class="text-center" style="width:20%;"><?= htmlspecialchars(t('Service Name')) ?></th>
                <th class="text-center"><?= htmlspecialchars(t('Description')) ?></th>
                <?php else: ?>
                <th class="text-center" style="width:100px;"><?= htmlspecialchars(t('Product Code')) ?></th>
                <th class="text-center"><?= htmlspecialchars(t('Item / Description')) ?></th>
                <?php endif; ?>
                <th class="text-right" style="width:<?= $svcLayout ? 70 : 80 ?>px;"><?= htmlspecialchars(t('Qty')) ?></th>
                <th class="text-right" style="width:<?= $svcLayout ? 100 : 105 ?>px;"><?= htmlspecialchars(t('Unit Price')) ?></th>
                <th class="text-right" style="width:115px;"><?= htmlspecialchars(t('Total (')) ?><?= $currency ?>)</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($items as $i => $item):
                $lineTotal = floatval($item['quantity']) * floatval($item['unit_price']);
                $unit = !empty($item['unit']) && empty($item['price_term_label']) ? ' ' . htmlspecialchars($item['unit']) : '';
            ?>
            <tr>
                <td class="text-center"><?= $i + 1 ?></td>
                <?php if ($svcLayout):
                    $svcDesc = trim((string)($item['description'] ?? '')) !== '' ? (string)$item['description'] : (string)($item['svc_description'] ?? ''); ?>
                <td style="overflow-wrap:anywhere;word-break:break-word;"><?= caseFormat($item['product_name'] ?? $item['item_name'] ?? '', 'Unknown Service') ?></td>
                <td class="svc-desc" style="overflow-wrap:anywhere;word-break:break-word;white-space:pre-line;"><?= htmlspecialchars(trim($svcDesc), ENT_QUOTES, 'UTF-8') ?></td>
                <?php else: ?>
                <td class="text-center"><?= !empty($item['sku']) ? htmlspecialchars($item['sku']) : '—' ?></td>
                <td><?= caseFormat($item['product_name'] ?? $item['item_name'] ?? '', 'Unknown Product') ?><?php if (!empty($item['description'])): ?><br><small style="color:#6c757d;font-size:10px;"><?= htmlspecialchars($item['description']) ?></small><?php endif; ?></td>
                <?php endif; ?>
                <td class="text-right"><?= floatval($item['quantity']) ?><?= $unit ?></td>
                <td class="text-right"><?= number_format($item['unit_price'], 2) ?></td>
                <td class="text-right fw-bold"><?= number_format($lineTotal, 2) ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <!-- TOTALS -->
    <div style="display:flex; justify-content:flex-end; margin-bottom:20px;">
        <div class="totals">
            <div class="totals-row">
                <span><?= htmlspecialchars(t('Subtotal:')) ?></span>
                <span><?= $currency ?> <?= number_format($order['subtotal'], 2) ?></span>
            </div>
            <?php if (floatval($order['discount_amount']) > 0): ?>
            <div class="totals-row">
                <span><?= htmlspecialchars(t('Discount:')) ?></span>
                <span>-<?= $currency ?> <?= number_format($order['discount_amount'], 2) ?></span>
            </div>
            <?php endif; ?>
            <div class="totals-row">
                <span><?= t('VAT (18%):') ?></span>
                <span><?= $currency ?> <?= number_format($order['tax_amount'], 2) ?></span>
            </div>
            <?php if (floatval($order['shipping_cost']) > 0): ?>
            <div class="totals-row">
                <span><?= htmlspecialchars(t('Shipping:')) ?></span>
                <span><?= $currency ?> <?= number_format($order['shipping_cost'], 2) ?></span>
            </div>
            <?php endif; ?>
            <div class="totals-row grand-total">
                <span><?= htmlspecialchars(t('GRAND TOTAL:')) ?></span>
                <span><?= $currency ?> <?= number_format($order['grand_total'], 2) ?></span>
            </div>
        </div>
    </div>

    <!-- NOTES + TERMS -->
    <div class="notes-section">
        <?php if (!empty($order['notes'])): ?>
        <div>
            <strong><?= htmlspecialchars(t('Notes:')) ?></strong>
            <p><?= nl2br(htmlspecialchars($order['notes'])) ?></p>
        </div>
        <?php endif; ?>
        <?php if (!empty($order['terms_conditions'])): ?>
        <div>
            <strong><?= htmlspecialchars(t('Terms & Conditions:')) ?></strong>
            <p><?= nl2br(htmlspecialchars($order['terms_conditions'])) ?></p>
        </div>
        <?php endif; ?>
    </div>

    <!-- DRAFT WATERMARK (position:fixed; only when status !== 'approved') -->
    <?php require ROOT_DIR . '/includes/workflow_draft_watermark.php'; ?>

    <!-- SIGNATURE / AUTHORIZATION — three_approval.md §6.3 canonical block.
         .totals on this page is already a flex item (no float), so the
         signature flows naturally. No clear:both wrapper required (mirrors
         print_quotation.php). -->
    <?php require ROOT_DIR . '/includes/workflow_signature_row.php'; ?>
    </div>


    <?php require_once ROOT_DIR . '/includes/print_footer_html.php'; ?>

</body>
</html>
