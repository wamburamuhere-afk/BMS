<?php
ob_start();
require_once __DIR__ . '/../../roots.php';
require_once __DIR__ . '/../../helpers.php';
global $pdo;

header('Content-Type: application/json');

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    ob_clean();
    echo json_encode(['error' => 'Unauthorized']);
    exit();
}

try {

// Get parameters from DataTables
$draw = $_GET['draw'] ?? 1;
$start = $_GET['start'] ?? 0;
$length = dt_page_length($_GET['length'] ?? null, 10);
$searchValue = $_GET['search']['value'] ?? '';

// Custom filters
$expense_account_id    = $_GET['expense_account_id'] ?? '';
$status                = $_GET['status'] ?? '';
$date_from             = $_GET['date_from'] ?? '';
$date_to               = $_GET['date_to'] ?? '';

// Left-panel tree filters (Expense Types & Categories): pick a Type to see all its
// expenses across its categories, or a single Category to see only that one.
// Payee scope (supplier / sub_contractor / staff) — both must be present to apply
$paid_to_type = in_array($_GET['paid_to_type'] ?? '', ['supplier', 'sub_contractor', 'staff'], true)
    ? $_GET['paid_to_type'] : '';
$paid_to_id   = (int)($_GET['paid_to_id'] ?? 0);

$filter_type_id       = (int)($_GET['filter_type_id'] ?? 0);
$filter_category_id   = (int)($_GET['filter_category_id'] ?? 0);
$filter_uncategorised = !empty($_GET['filter_uncategorised']);

$catSubtreeIds = []; $typeCatIds = [];
if ($filter_category_id > 0 || $filter_type_id > 0) {
    $allCats = $pdo->query("SELECT id, parent_id, type_id FROM expense_categories")->fetchAll(PDO::FETCH_ASSOC);
    $childrenOf = [];
    foreach ($allCats as $c) { if ($c['parent_id']) $childrenOf[(int)$c['parent_id']][] = (int)$c['id']; }
    if ($filter_category_id > 0) {                       // a category → itself + all descendants
        $stack = [$filter_category_id];
        while ($stack) { $id = (int)array_pop($stack); $catSubtreeIds[] = $id; foreach ($childrenOf[$id] ?? [] as $ch) $stack[] = $ch; }
        $catSubtreeIds = array_values(array_unique($catSubtreeIds));
    } else {                                             // a type → every category under that type
        foreach ($allCats as $c) { if ((int)$c['type_id'] === $filter_type_id) $typeCatIds[] = (int)$c['id']; }
    }
}

// Get order parameters
$orderColumnIndex = (int)($_GET['order'][0]['column'] ?? 0);
$orderDirection = strtolower((string)($_GET['order'][0]['dir'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';

// Define column mapping
// Define column mapping
// $enable_projects reflects BOTH the superadmin's platform grant AND the
// tenant's own "Enable Projects Module" setting; see projectsModuleActive()
// (core/project_scope.php).
$enable_projects = projectsModuleActive() ? 1 : 0;
$columns = [
    '',               // 0: S/NO
    'e.expense_date', // 1: Date
    'e.description',  // 2: Description
    '',               // 3: Category Path (not sortable)
];

if ($enable_projects == '1') {
    $columns[] = 'p.project_name'; // 4: Project
}

$columns = array_merge($columns, [
    'e.amount', // Amount
    '',         // Paid To (not sortable)
    'e.status', // Status
    ''          // Actions
]);

// Base query
$selectProjects = ($enable_projects == '1') ? ", p.project_name" : "";
$joinProjects = ($enable_projects == '1') ? "LEFT JOIN projects p ON e.project_id = p.project_id" : "";

$query = "SELECT 
          e.*, 
          ea.account_name as expense_account_name, 
          ba.account_name as bank_account_name,
          u.username as created_by_name,
          et.name as type_name,
          CASE
            WHEN e.paid_to_type = 'supplier'        THEN (SELECT supplier_name FROM suppliers       WHERE supplier_id  = e.paid_to_id)
            WHEN e.paid_to_type = 'sub_contractor'  THEN (SELECT supplier_name FROM sub_contractors WHERE supplier_id  = e.paid_to_id)
            WHEN e.paid_to_type = 'staff'           THEN (SELECT CONCAT(first_name, ' ', last_name) FROM employees    WHERE employee_id = e.paid_to_id)
            WHEN e.paid_to_type = 'other'           THEN e.payee_manual_name
            ELSE e.vendor
          END as paid_to_name
          $selectProjects
          FROM expenses e
          LEFT JOIN accounts ea ON e.expense_account_id = ea.account_id
          LEFT JOIN accounts ba ON e.bank_account_id = ba.account_id
          LEFT JOIN users u ON e.created_by = u.user_id
          LEFT JOIN expense_types et ON e.type_id = et.id
          $joinProjects
          WHERE 1=1";

$countQuery = "SELECT COUNT(*) FROM expenses e
               LEFT JOIN accounts ea ON e.expense_account_id = ea.account_id
               LEFT JOIN accounts ba ON e.bank_account_id = ba.account_id
               $joinProjects
               WHERE 1=1";

// Project scope: NULL project_id = general expense visible to all; set project_id = scoped
$scopeE = scopeFilterSqlNullable('project', 'e');
$query      .= $scopeE;
$countQuery .= $scopeE;

$params = [];

// Build the custom-filter clause ONCE so the list, the filtered count, and the
// summary cards all reflect the same filter set (incl. the left-panel tree pick).
$filterSql = '';
if (!empty($expense_account_id)) { $filterSql .= " AND e.expense_account_id = :expense_account_id"; $params[':expense_account_id'] = $expense_account_id; }
if (!empty($status))            { $filterSql .= " AND e.status = :status";                          $params[':status'] = $status; }
if (!empty($date_from))         { $filterSql .= " AND e.expense_date >= :date_from";                 $params[':date_from'] = $date_from; }
if (!empty($date_to))           { $filterSql .= " AND e.expense_date <= :date_to";                   $params[':date_to'] = $date_to; }

// Payee filter — used by the Expenses tab on a supplier / sub-contractor /
// staff record, which shows only what was paid to that one party.
if (!empty($paid_to_type) && $paid_to_id > 0) {
    $filterSql .= " AND e.paid_to_type = :paid_to_type AND e.paid_to_id = :paid_to_id";
    $params[':paid_to_type'] = $paid_to_type;
    $params[':paid_to_id']   = $paid_to_id;
}

// Left-panel tree filter (category subtree, whole type, or uncategorised).
if ($filter_uncategorised) {
    $filterSql .= " AND (e.type_id IS NULL OR e.type_id = 0)"
                . " AND e.expense_id NOT IN (SELECT expense_id FROM expense_category_map)";
} elseif (!empty($catSubtreeIds)) {
    $filterSql .= " AND e.expense_id IN (SELECT expense_id FROM expense_category_map WHERE category_id IN (" . implode(',', $catSubtreeIds) . "))";
} elseif ($filter_type_id > 0) {
    $clauses = ["e.type_id = " . (int)$filter_type_id];
    if (!empty($typeCatIds)) $clauses[] = "e.expense_id IN (SELECT expense_id FROM expense_category_map WHERE category_id IN (" . implode(',', $typeCatIds) . "))";
    $filterSql .= " AND (" . implode(' OR ', $clauses) . ")";
}

$query      .= $filterSql;
$countQuery .= $filterSql;
$statParams  = $params;   // snapshot for the stats query (before the table search adds its params)

// Add search filter if specified
if (!empty($searchValue)) {
    $searchCond = " AND (e.description LIKE :search1 OR 
                    e.reference_number LIKE :search2 OR 
                    ea.account_name LIKE :search3 OR
                    ba.account_name LIKE :search4 OR
                    e.amount LIKE :search5";
    
    if ($enable_projects == '1') {
        $searchCond .= " OR p.project_name LIKE :search6";
    }
    
    // Search in paid_to_name is tricky with subqueries in MySQL for some versions, 
    // but we can search in vendor column which often contains the name too
    $searchCond .= " OR e.vendor LIKE :search7";
    
    $searchCond .= ")";

    $query .= $searchCond;
    $countQuery .= $searchCond; 
    
    $params[':search1'] = "%$searchValue%";
    $params[':search2'] = "%$searchValue%";
    $params[':search3'] = "%$searchValue%";
    $params[':search4'] = "%$searchValue%";
    $params[':search5'] = "%$searchValue%";
    if ($enable_projects == '1') {
        $params[':search6'] = "%$searchValue%";
    }
    $params[':search7'] = "%$searchValue%";
}

// Get total filtered records
$countParams = $params;
$countStmt = $pdo->prepare($countQuery);
foreach ($countParams as $key => $value) {
    $countStmt->bindValue($key, $value);
}
$countStmt->execute();
$totalFiltered = $countStmt->fetchColumn();
$countStmt->closeCursor();

// Add sorting
if (isset($columns[$orderColumnIndex]) && !empty($columns[$orderColumnIndex])) {
    $orderBy = $columns[$orderColumnIndex];
    $query .= " ORDER BY $orderBy $orderDirection";
} elseif ($orderColumnIndex === 0 && $orderDirection === 'DESC') {
    // S/No descending = the normal newest-first order reversed (assets/js/bms-serial.js).
    $query .= " ORDER BY e.expense_date ASC, e.created_at ASC, e.expense_id ASC";
} else {
    $query .= " ORDER BY e.expense_date DESC, e.created_at DESC, e.expense_id DESC";
}

// Add pagination
$query .= " LIMIT :start, :length";
$params[':start'] = (int)$start;
$params[':length'] = (int)$length;

// Prepare and execute main query
$stmt = $pdo->prepare($query);
foreach ($params as $key => $value) {
    if ($key === ':start' || $key === ':length') {
        $stmt->bindValue($key, $value, PDO::PARAM_INT);
    } else {
        $stmt->bindValue($key, $value);
    }
}
$stmt->execute();
$expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);
$stmt->closeCursor();

// Fetch categories for the current set of expenses (Many-to-Many)
if (!empty($expenses)) {
    $expenseIds = array_column($expenses, 'expense_id');
    $placeholders = implode(',', array_fill(0, count($expenseIds), '?'));
    
    $catStmt = $pdo->prepare("
        SELECT ecm.expense_id, ec.id as category_id, ec.name as category_name 
        FROM expense_category_map ecm
        JOIN expense_categories ec ON ecm.category_id = ec.id
        WHERE ecm.expense_id IN ($placeholders)
    ");
    $catStmt->execute($expenseIds);
    $allCategories = $catStmt->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);
    
    foreach ($expenses as &$exp) {
        $exp['categories'] = $allCategories[$exp['expense_id']] ?? [];
    }
    unset($exp); // break the reference — every foreach below reuses $exp by value

    // Build full category paths (Type › Category › Sub-category)
    $allCatIds = [];
    foreach ($expenses as $exp) {
        foreach ($exp['categories'] as $cat) {
            $allCatIds[] = (int)$cat['category_id'];
        }
    }
    $allCatIds = array_unique($allCatIds);

    if (!empty($allCatIds)) {
        $catMap = [];
        $toFetch = $allCatIds;
        while (!empty($toFetch)) {
            $ph = implode(',', array_fill(0, count($toFetch), '?'));
            $cStmt = $pdo->prepare("SELECT id, name, parent_id, type_id FROM expense_categories WHERE id IN ($ph)");
            $cStmt->execute(array_values($toFetch));
            $fetched = $cStmt->fetchAll(PDO::FETCH_ASSOC);
            $toFetch = [];
            foreach ($fetched as $row) {
                $catMap[$row['id']] = $row;
                if ($row['parent_id'] && !isset($catMap[$row['parent_id']])) {
                    $toFetch[] = (int)$row['parent_id'];
                }
            }
            $toFetch = array_unique(array_filter($toFetch));
        }

        $typeIds = array_unique(array_filter(array_column(array_values($catMap), 'type_id')));
        $typeMap = [];
        if (!empty($typeIds)) {
            $tph = implode(',', array_fill(0, count($typeIds), '?'));
            $tStmt = $pdo->prepare("SELECT id, name FROM expense_types WHERE id IN ($tph)");
            $tStmt->execute(array_values($typeIds));
            foreach ($tStmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
                $typeMap[$t['id']] = $t['name'];
            }
        }

        foreach ($expenses as &$exp) {
            foreach ($exp['categories'] as &$cat) {
                $cid = (int)$cat['category_id'];
                $path = [];
                $cur = $cid;
                $visited = [];
                while ($cur && isset($catMap[$cur]) && !in_array($cur, $visited)) {
                    $visited[] = $cur;
                    array_unshift($path, $catMap[$cur]['name']);
                    $cur = (int)($catMap[$cur]['parent_id'] ?? 0);
                }
                if (isset($catMap[$cid]) && isset($typeMap[$catMap[$cid]['type_id']])) {
                    array_unshift($path, $typeMap[$catMap[$cid]['type_id']]);
                }
                $cat['category_path'] = implode(' › ', $path);
            }
            unset($cat); // break the inner reference before the next $exp['categories']
        }
        unset($exp); // break the outer reference — the daily-total loop below reuses $exp by value
    }

    // Compute daily category totals (sum of all expenses in same category on same date)
    $dateCatPairs = [];
    foreach ($expenses as $exp) {
        if (!empty($exp['categories'])) {
            $date = substr($exp['expense_date'], 0, 10);
            $catId = (int)($exp['categories'][0]['category_id'] ?? 0);
            if ($catId) {
                $key = $date . '|' . $catId;
                $dateCatPairs[$key] = ['date' => $date, 'cat_id' => $catId];
            }
        }
    }

    if (!empty($dateCatPairs)) {
        $conditions = [];
        $dcParams = [];
        foreach ($dateCatPairs as $pair) {
            $conditions[] = "(DATE(e2.expense_date) = ? AND ecm2.category_id = ?)";
            $dcParams[] = $pair['date'];
            $dcParams[] = $pair['cat_id'];
        }
        $dcStmt = $pdo->prepare("
            SELECT DATE(e2.expense_date) as edate, ecm2.category_id, SUM(e2.amount) as day_total
            FROM expenses e2
            JOIN expense_category_map ecm2 ON e2.expense_id = ecm2.expense_id
            WHERE " . implode(' OR ', $conditions) . "
            GROUP BY DATE(e2.expense_date), ecm2.category_id
        ");
        $dcStmt->execute($dcParams);
        $dailyTotals = [];
        while ($drow = $dcStmt->fetch(PDO::FETCH_ASSOC)) {
            $dailyTotals[$drow['edate']][$drow['category_id']] = (float)$drow['day_total'];
        }

        foreach ($expenses as &$exp) {
            $exp['daily_category_total'] = null;
            if (!empty($exp['categories'])) {
                $date = substr($exp['expense_date'], 0, 10);
                $catId = (int)($exp['categories'][0]['category_id'] ?? 0);
                if ($catId && isset($dailyTotals[$date][$catId])) {
                    $exp['daily_category_total'] = $dailyTotals[$date][$catId];
                }
            }
        }
        unset($exp); // defensive — nothing reuses $exp after this today, but a future edit might
    }
}

// Get total records without filters (same nullable scope: include general + assigned-project expenses)
$totalRecords_stmt = $pdo->prepare("SELECT COUNT(*) FROM expenses WHERE 1=1 " . scopeFilterSqlNullable('project'));
$totalRecords_stmt->execute();
$totalRecords = $totalRecords_stmt->fetchColumn();

// Summary card stats — scoped identically to list AND honouring the active filters
// (so picking a Type/Category on the left shows that selection's totals).
$statsQuery = "SELECT
               COUNT(*) as filtered_count,
               SUM(amount) as total_expenses,
               SUM(CASE WHEN YEAR(expense_date) = YEAR(CURRENT_DATE) AND MONTH(expense_date) = MONTH(CURRENT_DATE) THEN amount ELSE 0 END) as month_total,
               SUM(CASE WHEN YEAR(expense_date) = YEAR(CURRENT_DATE) THEN amount ELSE 0 END) as year_total
               FROM expenses e WHERE 1=1 " . scopeFilterSqlNullable('project', 'e') . $filterSql;
$statsStmt = $pdo->prepare($statsQuery);
$statsStmt->execute($statParams);
$stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

// Prepare response
$response = [
    'draw' => (int)$draw,
    'recordsTotal' => (int)$totalRecords,
    'recordsFiltered' => (int)$totalFiltered,
    'data' => $expenses,
    'filteredCount' => (int)($stats['filtered_count'] ?? 0),   // count for the active filter (drives the Records card)
    'totalExpenses' => (float)($stats['total_expenses'] ?? 0),
    'monthTotal' => (float)($stats['month_total'] ?? 0),
    'yearTotal' => (float)($stats['year_total'] ?? 0)
];

ob_clean();
echo json_encode($response);

} catch (PDOException $e) {
    ob_clean();
    error_log('get_expenses.php PDO error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'draw'            => (int)($draw ?? 1),
        'recordsTotal'    => 0,
        'recordsFiltered' => 0,
        'data'            => [],
        'error'           => strtr(t('Database error: {0}'), ['{0}' => $e->getMessage()]),
    ]);
} catch (Exception $e) {
    ob_clean();
    error_log('get_expenses.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'draw'            => (int)($draw ?? 1),
        'recordsTotal'    => 0,
        'recordsFiltered' => 0,
        'data'            => [],
        'error'           => strtr(t('Server error: {0}'), ['{0}' => $e->getMessage()]),
    ]);
}
?>
