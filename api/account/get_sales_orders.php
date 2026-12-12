<?php
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../core/permissions.php';
require_once __DIR__ . '/../../core/warehouse_scope.php';
require_once __DIR__ . '/../../core/invoice_payments.php';   // per-invoice share of split receipts

header('Content-Type: application/json');

require_once __DIR__ . '/../../core/dt_order.php';

// Header sorting; S/No = the normal newest-first order (core/dt_order.php).
$order_sql = dtOrderSql($_GET, [
    'order_number'   => 'so.order_number',
    'order_date'     => 'so.order_date',
    'customer_name'  => 'customer_name',
    'project_name'   => 'project_name',
    'warehouse_name' => 'warehouse_name',
    'order_type'     => 'order_type',
    'total_items'    => 'total_items',
    'grand_total'    => 'so.grand_total',
    'display_status' => 'display_status',
], 'so.order_date DESC, so.created_at DESC, so.sales_order_id DESC',
   'so.order_date ASC, so.created_at ASC, so.sales_order_id ASC', 'so.sales_order_id');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// Check permissions
if (!canView('sales_orders')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied')]);
    exit;
}

try {
    global $pdo;

    // Get filter parameters
    $status_filter = $_GET['status'] ?? '';
    $customer_filter = intval($_GET['customer'] ?? 0);
    $salesperson_filter = intval($_GET['salesperson'] ?? 0);
    $date_from = $_GET['date_from'] ?? '';
    $date_to = $_GET['date_to'] ?? '';
    $payment_filter = $_GET['payment_status'] ?? '';
    $warehouse_filter = intval($_GET['warehouse'] ?? 0);

    if ($warehouse_filter > 0 && !userCan('warehouse', $warehouse_filter)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => isShopLabel() ? t('Access denied: this shop is not in your assigned scope.') : t('Access denied: this warehouse is not in your assigned scope.')]);
        exit;
    }

    // Get DataTables parameters
    $draw = isset($_GET['draw']) ? intval($_GET['draw']) : 1;
    $start = isset($_GET['start']) ? intval($_GET['start']) : 0;
    $length = dt_page_length($_GET['length'] ?? null, 10);
    $search_value = isset($_GET['search']['value']) ? $_GET['search']['value'] : '';

    // Base query conditions — always exclude quotations (is_quote = 1)
    $where_conditions = ["so.is_quote = 0"];
    $params = [];

    // Apply filters
    if (!empty($status_filter)) {
        if ($status_filter === 'partially_delivered') {
            $where_conditions[] = "so.total_delivered > 0 AND so.total_delivered < so.total_ordered";
        } else {
            $where_conditions[] = "so.status = ?";
            $params[] = $status_filter;
        }
    }

    if ($customer_filter > 0) {
        $where_conditions[] = "so.customer_id = ?";
        $params[] = $customer_filter;
    }

    if ($salesperson_filter > 0) {
        $where_conditions[] = "so.salesperson_id = ?";
        $params[] = $salesperson_filter;
    }

    if (!empty($date_from)) {
        $where_conditions[] = "so.order_date >= ?";
        $params[] = $date_from;
    }

    if (!empty($date_to)) {
        $where_conditions[] = "so.order_date <= ?";
        $params[] = $date_to;
    }

    if (!empty($search_value)) {
        $where_conditions[] = "(so.order_number LIKE ? OR so.reference LIKE ? OR c.customer_name LIKE ?)";
        $search_term = "%$search_value%";
        $params[] = $search_term;
        $params[] = $search_term;
        $params[] = $search_term;
    }

    if ($warehouse_filter > 0) {
        $where_conditions[] = "so.warehouse_id = ?";
        $params[] = $warehouse_filter;
    }

    // Invoice form picker: only orders that still have a quantity left to bill
    // (cancelled invoices don't count), and not just the first page of them.
    if (!empty($_GET['for_invoicing'])) {
        $where_conditions[] = "EXISTS (
            SELECT 1 FROM sales_order_items fi_soi
             WHERE fi_soi.order_id = so.sales_order_id
               AND fi_soi.quantity > COALESCE((
                   SELECT SUM(fi_ii.quantity)
                     FROM invoice_items fi_ii
                     JOIN invoices fi_i ON fi_i.invoice_id = fi_ii.invoice_id AND fi_i.status <> 'cancelled'
                    WHERE fi_ii.order_item_id = fi_soi.order_item_id), 0) + 0.0005)";
        $length = 500;
    }

    $where_sql = implode(" AND ", $where_conditions);

    // Phase C — project-scope filter. Nullable, not strict: a sales order
    // with no project (warehouse-only access, no project assignment) must
    // still be visible to a user with zero project assignments —
    // scopeFilterSql() (strict) would hard-block them with "AND 0" even
    // when their warehouse grant legitimately covers the row. Found
    // 2026-07-17: a warehouse-only user's own newly-created order was
    // invisible in this list because of it.
    // Phase 6 (pos_upgrade_plan.md) — warehouse scope applied only when the
    // user has been explicitly configured via the warehouse-grant UI. Sales-only
    // users have an empty project-derived warehouse list (they never touch POs/
    // GRNs/deliveries), so applying it unconditionally resolves to
    // "AND so.warehouse_id IS NULL" and hides their own warehouse-assigned orders.
    // Same guard as warehousesForSelect() in warehouse_scope.php.
    $scopeSO = scopeFilterSqlNullable('project', 'so');
    if (!empty($_SESSION['scope']['warehouse_explicit'])) {
        $scopeSO .= scopeFilterSqlNullable('warehouse', 'so');
    }

    // 1. Get Total Count (scope-aware, orders only)
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM sales_orders WHERE is_quote = 0 " . scopeFilterSqlNullable('project'));
    $stmt->execute();
    $recordsTotal = $stmt->fetchColumn();

    // 2. Get Filtered Count and Stats (with filters)
    // We do one query to get stats sum and count
    $stats_query = "
        SELECT
            COUNT(DISTINCT so.sales_order_id) as count,
            COALESCE(SUM(so.grand_total), 0) as total_value,
            SUM(CASE WHEN so.status = 'pending' THEN 1 ELSE 0 END) as pending_count,
            SUM(CASE WHEN so.status = 'reviewed' THEN 1 ELSE 0 END) as reviewed_count,
            SUM(CASE WHEN so.status = 'approved' THEN 1 ELSE 0 END) as approved_count,
            SUM(CASE WHEN so.status = 'processing' THEN 1 ELSE 0 END) as processing_count,
            SUM(CASE WHEN so.status = 'delivered' THEN 1 ELSE 0 END) as delivered_count,
            SUM(CASE WHEN so.total_delivered > 0 AND so.total_delivered < so.total_ordered THEN 1 ELSE 0 END) as partially_delivered_count,
            COALESCE(SUM(pay_agg.order_paid), 0) as total_collected
        FROM sales_orders so
        LEFT JOIN customers c ON so.customer_id = c.customer_id
        LEFT JOIN (
            SELECT i2.order_id, COALESCE(SUM(p2.amount), 0) as order_paid
            FROM invoices i2
            LEFT JOIN " . invoiceAppliedPaymentsSql() . " p2 ON i2.invoice_id = p2.invoice_id AND p2.status = 'completed'
            WHERE i2.status != 'cancelled'
            GROUP BY i2.order_id
        ) pay_agg ON so.sales_order_id = pay_agg.order_id
        WHERE $where_sql $scopeSO
    ";

    $stmt = $pdo->prepare($stats_query);
    $stmt->execute($params);
    $stats_result = $stmt->fetch(PDO::FETCH_ASSOC);
    $recordsFiltered = $stats_result['count'];

    // Build HAVING clause for payment filter
    $having_sql = '';
    if (!empty($payment_filter)) {
        if ($payment_filter === 'paid') {
            $having_sql = "HAVING COALESCE(SUM(p.amount), 0) >= so.grand_total * 0.999";
        } elseif ($payment_filter === 'partial') {
            $having_sql = "HAVING COALESCE(SUM(p.amount), 0) > 0 AND COALESCE(SUM(p.amount), 0) < so.grand_total * 0.999";
        } elseif ($payment_filter === 'unpaid') {
            $having_sql = "HAVING COALESCE(SUM(p.amount), 0) <= 0";
        }
        if ($having_sql) {
            $cnt_stmt = $pdo->prepare("
                SELECT COUNT(*) FROM (
                    SELECT so.sales_order_id
                    FROM sales_orders so
                    LEFT JOIN customers c ON so.customer_id = c.customer_id
                    LEFT JOIN invoices i ON so.sales_order_id = i.order_id AND i.status != 'cancelled'
                    LEFT JOIN " . invoiceAppliedPaymentsSql() . " p ON i.invoice_id = p.invoice_id AND p.status = 'completed'
                    WHERE $where_sql $scopeSO
                    GROUP BY so.sales_order_id
                    $having_sql
                ) pf_count
            ");
            $cnt_stmt->execute($params);
            $recordsFiltered = (int)$cnt_stmt->fetchColumn();
        }
    }

    // 3. Get Data (with Limit/Offset)
    $query = "
        SELECT 
            so.sales_order_id, so.order_number, so.customer_id, so.order_date, so.delivery_date, 
            so.status, so.grand_total, so.tax_amount, so.discount_amount, so.shipping_cost,
            so.currency, so.payment_terms, so.reference, so.total_ordered, so.notes,
            so.total_delivered, so.total_invoiced,
            proj.project_name,
            w.warehouse_name,
            c.customer_name,
            c.company_name,
            c.phone as customer_phone,
            c.email as customer_email,
            u1.username as created_by_name,
            u2.username as salesperson_name,
            u3.username as updated_by_name,
            (SELECT COUNT(*) FROM sales_order_items WHERE order_id = so.sales_order_id) as total_items,
            COUNT(DISTINCT i.invoice_id) as invoice_count,
            COALESCE(SUM(p.amount), 0) as total_paid,
            CASE
                WHEN so.status = 'cancelled' THEN 'cancelled'
                WHEN so.status = 'completed' THEN 'completed'
                WHEN so.status = 'delivered' THEN 'delivered'
                WHEN so.total_delivered > 0 AND so.total_delivered < so.total_ordered THEN 'partially_delivered'
                WHEN so.status = 'approved' THEN 'approved'
                WHEN so.status = 'reviewed' THEN 'reviewed'
                ELSE 'pending'
            END as display_status,
            CASE
                WHEN so.warehouse_id IS NOT NULL
                     AND EXISTS (
                         SELECT 1 FROM sales_order_items _soi
                         JOIN products _p ON _p.product_id = _soi.product_id
                         WHERE _soi.order_id = so.sales_order_id
                           AND COALESCE(_p.is_service, 0) = 0
                           AND COALESCE(_p.track_inventory, 1) = 1
                     ) THEN 'Inventory'
                ELSE 'Non-Inventory'
            END as order_type
        FROM sales_orders so
        LEFT JOIN customers c ON so.customer_id = c.customer_id
        LEFT JOIN projects proj ON so.project_id = proj.project_id
        LEFT JOIN warehouses w ON so.warehouse_id = w.warehouse_id
        LEFT JOIN users u1 ON so.created_by = u1.user_id
        LEFT JOIN users u2 ON so.salesperson_id = u2.user_id
        LEFT JOIN users u3 ON so.updated_by = u3.user_id
        LEFT JOIN invoices i ON so.sales_order_id  = i.order_id AND i.status != 'cancelled'
        LEFT JOIN " . invoiceAppliedPaymentsSql() . " p ON i.invoice_id = p.invoice_id AND p.status = 'completed'
        WHERE $where_sql $scopeSO
        GROUP BY so.sales_order_id
        $having_sql
        ORDER BY $order_sql
        LIMIT ? OFFSET ?
    ";

    // Add limit/offset to params
    // Note: PDO params must be passed by reference or value properly if executed directly, 
    // but mixing named (:limit) and positional (?) parameters is tricky.
    // It's safer to use all positional or all named. 
    // Let's stick to standard prepare/execute with the existing params array, then bind limit/offset manually.
    
    $stmt = $pdo->prepare($query);
    
    // Bind positionals 1-based
    // Bind positionals 1-based
    $param_index = 1;
    foreach ($params as $v) {
        $stmt->bindValue($param_index++, $v);
    }
    
    // Bind limit/offset
    $stmt->bindValue($param_index++, (int)$length, PDO::PARAM_INT);
    $stmt->bindValue($param_index++, (int)$start, PDO::PARAM_INT);
    
    $stmt->execute();
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'draw' => $draw,
        'recordsTotal' => intval($recordsTotal),
        'recordsFiltered' => intval($recordsFiltered),
        'data' => $orders,
        'stats' => [
            'total_orders' => intval($stats_result['count']),
            'total_value' => floatval($stats_result['total_value']),
            'total_collected' => floatval($stats_result['total_collected'] ?? 0),
            'pending_count' => intval($stats_result['pending_count']),
            'reviewed_count' => intval($stats_result['reviewed_count']),
            'approved_count' => intval($stats_result['approved_count']),
            'completed_count' => intval($stats_result['completed_count'] ?? 0),
            'processing_count' => intval($stats_result['processing_count']),
            'delivered_count' => intval($stats_result['delivered_count']),
            'partially_delivered_count' => intval($stats_result['partially_delivered_count'])
        ]
    ]);

} catch (Exception $e) {
    error_log("Error fetching sales orders: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => t('Database error')]);
}
