<?php
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/permissions.php';
require_once __DIR__ . '/../core/dt_order.php';

// Ensure no output before JSON
ob_clean(); 
header('Content-Type: application/json');

if (!isAuthenticated()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

try {
    global $pdo;

    // Get filter parameters
    $status_filter = $_GET['status'] ?? '';
    $category_filter = intval($_GET['category'] ?? 0);
    $country_filter = $_GET['country'] ?? '';
    $city_filter = $_GET['city'] ?? '';

    // Get DataTables parameters
    $draw = isset($_GET['draw']) ? intval($_GET['draw']) : 1;
    $start = isset($_GET['start']) ? intval($_GET['start']) : 0;
    $length = dt_page_length($_GET['length'] ?? null, 10);
    $search_value = isset($_GET['search']['value']) ? $_GET['search']['value'] : '';
    // Header sorting; S/No = the normal A→Z order (core/dt_order.php).
    $order_sql = dtOrderSql($_GET, [
        'customer_code'  => 'c.customer_code',
        'customer_name'  => 'c.customer_name',
        'contact_person' => 'c.contact_person',
        'address'        => 'c.address',
        'category_name'  => 'cc.category_name',
        'total_orders'   => 'total_orders',
        'total_invoices' => 'total_invoices',
        'pending_orders' => 'pending_orders',
        'total_unpaid'   => 'total_unpaid',
        'status'         => 'c.status',
    ], 'c.customer_name ASC, c.customer_id ASC', 'c.customer_name DESC, c.customer_id DESC', 'c.customer_id');

    // Base query conditions
    $where_conditions = ["c.status != 'deleted'"];
    $params = [];

    // Apply filters
    if (!empty($status_filter)) {
        $where_conditions[] = "c.status = ?";
        $params[] = $status_filter;
    }

    if ($category_filter > 0) {
        $where_conditions[] = "c.category_id = ?";
        $params[] = $category_filter;
    }

    if (!empty($country_filter)) {
        $where_conditions[] = "c.country LIKE ?";
        $params[] = "%$country_filter%";
    }

    if (!empty($city_filter)) {
        $where_conditions[] = "c.city LIKE ?";
        $params[] = "%$city_filter%";
    }

    if (!empty($search_value)) {
        $where_conditions[] = "(c.customer_name LIKE ? OR c.company_name LIKE ? OR c.customer_code LIKE ? OR c.email LIKE ? OR c.phone LIKE ? OR c.contact_person LIKE ?)";
        $search_term = "%$search_value%";
        $params[] = $search_term;
        $params[] = $search_term;
        $params[] = $search_term;
        $params[] = $search_term;
        $params[] = $search_term;
        $params[] = $search_term;
    }

    // Attention mode — "Customers Over Credit Limit": active customers whose unpaid
    // invoice balance exceeds their credit limit (mirrors dashboard credit_over).
    if (isset($_GET['attention']) && $_GET['attention'] === '1') {
        $where_conditions[] = "c.status = 'active'";
        $where_conditions[] = "c.credit_limit > 0";
        $where_conditions[] = "(SELECT COALESCE(SUM(i.grand_total - i.paid_amount), 0)
                                  FROM invoices i
                                 WHERE i.customer_id = c.customer_id
                                   AND i.status NOT IN ('paid','cancelled','draft')) > c.credit_limit";
    }

    $scope_sql = scopeFilterSqlNullable('project', 'c');
    $where_sql = implode(" AND ", $where_conditions) . $scope_sql;

    // 1. Get Total Count (total records in table context)
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM customers c WHERE c.status != 'deleted'" . $scope_sql);
    $stmt->execute();
    $recordsTotal = $stmt->fetchColumn();

    // 2. Get Filtered Count and Stats
    $stats_query = "
        SELECT 
            COUNT(*) as count,
            SUM(CASE WHEN c.status = 'active' THEN 1 ELSE 0 END) as active_count,
            SUM(CASE WHEN c.status = 'inactive' THEN 1 ELSE 0 END) as inactive_count,
            SUM(CASE WHEN c.status = 'suspended' THEN 1 ELSE 0 END) as suspended_count,
            SUM(CASE WHEN c.status = 'blacklisted' THEN 1 ELSE 0 END) as blacklisted_count
        FROM customers c
        WHERE $where_sql
    ";
    
    $stmt = $pdo->prepare($stats_query);
    $stmt->execute($params);
    $stats_result = $stmt->fetch(PDO::FETCH_ASSOC);
    $recordsFiltered = $stats_result['count'] ?? 0;

    // 3. Get Data (with Limit/Offset)
    $query = "
        SELECT 
            c.*,
            cc.category_name,
            COALESCE(ord_stats.total_orders, 0) as total_orders,
            COALESCE(ord_stats.pending_orders, 0) as pending_orders,
            COALESCE(ord_stats.completed_orders, 0) as completed_orders,
            COALESCE(inv_stats.total_invoices, 0) as total_invoices,
            COALESCE(inv_stats.total_paid, 0) as total_paid,
            COALESCE(inv_stats.total_unpaid, 0) as total_unpaid
        FROM customers c
        LEFT JOIN customer_categories cc ON c.category_id = cc.category_id
        LEFT JOIN (
            SELECT 
                customer_id, 
                COUNT(*) as total_orders,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_orders,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_orders
            FROM sales_orders
            GROUP BY customer_id
        ) ord_stats ON c.customer_id = ord_stats.customer_id
        LEFT JOIN (
            SELECT 
                customer_id, 
                COUNT(*) as total_invoices,
                SUM(CASE WHEN status = 'paid' THEN grand_total ELSE 0 END) as total_paid,
                SUM(CASE WHEN status != 'paid' AND status != 'cancelled' THEN grand_total ELSE 0 END) as total_unpaid
            FROM invoices
            GROUP BY customer_id
        ) inv_stats ON c.customer_id = inv_stats.customer_id
        WHERE $where_sql
        ORDER BY $order_sql
        LIMIT ? OFFSET ?
    ";

    $stmt = $pdo->prepare($query);
    
    $param_index = 1;
    foreach ($params as $v) {
        $stmt->bindValue($param_index++, $v);
    }
    
    $stmt->bindValue($param_index++, (int)$length, PDO::PARAM_INT);
    $stmt->bindValue($param_index++, (int)$start, PDO::PARAM_INT);
    
    $stmt->execute();
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Actions menu: "View Orders" / "View Invoices" show only when the page they
    // open has something for this user. Same rules as those two lists: real
    // orders only (no quotations), no cancelled invoices, same scope filters.
    // total_orders / total_invoices above are column figures and stay as they are.
    $order_counts = $invoice_counts = [];
    $ids = implode(',', array_map('intval', array_column($customers, 'customer_id')));
    require_once __DIR__ . '/../core/pos_nav.php';
    if ($ids !== '' && !posSimpleModeEnabled()) {   // Smart BMS only
        if (canView('sales_orders')) {
            $order_scope = scopeFilterSqlNullable('project', 'so');
            if (!empty($_SESSION['scope']['warehouse_explicit'])) {
                $order_scope .= scopeFilterSqlNullable('warehouse', 'so');
            }
            $order_counts = $pdo->query(
                "SELECT so.customer_id, COUNT(*) FROM sales_orders so
                  WHERE so.is_quote = 0 AND so.customer_id IN ($ids) $order_scope
                  GROUP BY so.customer_id"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        if (canView('invoices')) {
            $invoice_scope = scopeFilterSqlNullable('project', 'i') . scopeFilterSqlNullable('warehouse', 'i');
            $invoice_counts = $pdo->query(
                "SELECT i.customer_id, COUNT(*) FROM invoices i
                  WHERE i.status != 'cancelled' AND i.customer_id IN ($ids) $invoice_scope
                  GROUP BY i.customer_id"
            )->fetchAll(PDO::FETCH_KEY_PAIR);
        }
    }
    foreach ($customers as &$customer_row) {
        $customer_row['viewable_orders']   = (int)($order_counts[$customer_row['customer_id']] ?? 0);
        $customer_row['viewable_invoices'] = (int)($invoice_counts[$customer_row['customer_id']] ?? 0);
    }
    unset($customer_row);

    echo json_encode([
        'success' => true,
        'draw' => $draw,
        'recordsTotal' => intval($recordsTotal),
        'recordsFiltered' => intval($recordsFiltered),
        'data' => $customers,
        'stats' => [
            'total' => intval($recordsTotal),
            'filtered' => intval($recordsFiltered),
            'active' => intval($stats_result['active_count'] ?? 0),
            'inactive' => intval($stats_result['inactive_count'] ?? 0),
            'suspended' => intval($stats_result['suspended_count'] ?? 0),
            'blacklisted' => intval($stats_result['blacklisted_count'] ?? 0)
        ]
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => t('Database error: ') . $e->getMessage()]);
}
?>
