<?php
// API endpoint for fetching employees with server-side pagination
header('Content-Type: application/json');

// Ensure error reporting is captured for debugging
ini_set('display_errors', 0);
ini_set('log_errors', 1);
error_reporting(E_ALL);

// Ensure no previous output
if (ob_get_length()) ob_clean();

// Include core logic which handles session and database
require_once __DIR__ . '/../roots.php'; 

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    error_log("get_employees API: Unauthorized - No user_id in session");
    echo json_encode([
        'error' => t('Unauthorized access'),
        'data' => [],
        'recordsTotal' => 0,
        'recordsFiltered' => 0
    ]);
    exit();
}
if (!canView('employees')) {
    echo json_encode([
        'error' => t('Access Denied'),
        'data' => [],
        'recordsTotal' => 0,
        'recordsFiltered' => 0
    ]);
    exit();
}

// Log API call for debugging
error_log("get_employees API called by user: " . $_SESSION['user_id']);

try {
    // DataTables parameters
    $draw = isset($_GET['draw']) ? intval($_GET['draw']) : 1;
    $start = isset($_GET['start']) ? intval($_GET['start']) : 0;
    $length = dt_page_length($_GET['length'] ?? null, 10);
    $searchValue = isset($_GET['search']['value']) ? $_GET['search']['value'] : '';
    
    // Order parameters
    $orderColumnIndex = isset($_GET['order'][0]['column']) ? intval($_GET['order'][0]['column']) : 0;
    $orderDir = strtolower((string)($_GET['order'][0]['dir'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
    
    // Column mapping for ordering — page column N shows data index N-1
    // (column 0 is S/No, assets/js/bms-serial.js), so look up N-1. S/No itself
    // is the normal by-name order, reversed when descending.
    $columns = [
        0 => 'e.employee_number',
        1 => 'e.first_name',
        2 => 'd.department_name',
        3 => 'des.designation_name',
        4 => 'pr.project_name',
        5 => 'e.employment_status',
        6 => 'total_attendance',
        7 => 'total_leaves',
        8 => 'total_payrolls',
        9 => 'e.hire_date',
    ];
    
    $sortCol = ($orderColumnIndex > 0 && isset($columns[$orderColumnIndex - 1])) ? $columns[$orderColumnIndex - 1] : 'e.first_name';
    
    // Phase D — project-scope filter (nullable: global employees visible to all assigned users)
    $scopeE = function_exists('scopeFilterSqlNullable') ? scopeFilterSqlNullable('project', 'e') : '';

    // Base Table Joins
    $baseFrom = "
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.department_id
        LEFT JOIN designations des ON e.designation_id = des.designation_id
        LEFT JOIN employment_types et ON e.employment_type_id = et.type_id
        LEFT JOIN projects pr ON e.project_id = pr.project_id
        LEFT JOIN (
            SELECT employee_id, COUNT(*) as attendance_count FROM attendance GROUP BY employee_id
        ) a ON e.employee_id = a.employee_id
        LEFT JOIN (
            SELECT employee_id, COUNT(*) as leaves_count FROM leaves GROUP BY employee_id
        ) l ON e.employee_id = l.employee_id
        LEFT JOIN (
            SELECT employee_id, COUNT(*) as payrolls_count FROM payroll GROUP BY employee_id
        ) p ON e.employee_id = p.employee_id
        WHERE e.status = 'active'
        $scopeE
    ";
    
    // Search Filter
    $searchQuery = "";
    $searchParams = [];
    
    if (!empty($searchValue)) {
        $searchQuery = " AND (
            e.employee_number LIKE :search OR
            e.first_name LIKE :search OR
            e.last_name LIKE :search OR
            e.email LIKE :search OR
            e.phone LIKE :search OR
            d.department_name LIKE :search OR
            des.designation_name LIKE :search OR
            e.employment_status LIKE :search
        )";
        $searchParams[':search'] = "%$searchValue%";
    }

    // Exact-list filters the HR Dashboard links send (employees.php passes them through),
    // so the list a card opens has the same rows the card counted.
    $fEmployment = (string)($_GET['employment_status'] ?? '');
    if (in_array($fEmployment, ['active', 'contract', 'probation'], true)) {
        $searchQuery .= " AND e.employment_status = :f_employment";
        $searchParams[':f_employment'] = $fEmployment;
    }
    $fProbation = (string)($_GET['probation'] ?? '');
    if ($fProbation === 'overdue') {
        $searchQuery .= " AND e.employment_status = 'probation' AND e.probation_end_date > '1900-01-01' AND e.probation_end_date < CURDATE()";
    } elseif ($fProbation === 'nodate') {
        $searchQuery .= " AND e.employment_status = 'probation' AND (e.probation_end_date IS NULL OR e.probation_end_date <= '1900-01-01')";
    } elseif ($fProbation === 'ending30') {
        $searchQuery .= " AND e.employment_status = 'probation' AND e.probation_end_date >= CURDATE() AND DATEDIFF(e.probation_end_date, CURDATE()) <= 30";
    }
    $fDepartment = (string)($_GET['department'] ?? '');
    if ($fDepartment === 'none') {
        $searchQuery .= " AND (e.department_id IS NULL OR e.department_id NOT IN (SELECT department_id FROM departments WHERE status = 'active'))";
    } elseif (ctype_digit($fDepartment)) {
        $searchQuery .= " AND e.department_id = :f_department";
        $searchParams[':f_department'] = (int)$fDepartment;
    }
    $fJoined = (string)($_GET['joined_year'] ?? '');
    if (preg_match('/^\d{4}$/', $fJoined)) {
        $searchQuery .= " AND YEAR(e.hire_date) = :f_joined";
        $searchParams[':f_joined'] = (int)$fJoined;
    }

    // 1. Get total records (scope-aware: respect project assignment)
    $scopeTotal = function_exists('scopeFilterSqlNullable') ? scopeFilterSqlNullable('project', 'employees') : '';
    $stmtTotal = $pdo->query("SELECT COUNT(*) as total FROM employees WHERE status = 'active' $scopeTotal");
    $totalRecords = $stmtTotal->fetch(PDO::FETCH_ASSOC)['total'];
    
    // 2. Get filtered records count
    $filteredSql = "SELECT COUNT(*) as total " . $baseFrom . $searchQuery;
    $stmtFiltered = $pdo->prepare($filteredSql);
    $stmtFiltered->execute($searchParams);
    $filteredRecords = $stmtFiltered->fetch(PDO::FETCH_ASSOC)['total'];
    
    // 3. Get actual data
    $sql = "
        SELECT 
            e.employee_id,
            e.employee_number,
            e.first_name,
            e.last_name,
            e.middle_name,
            e.employment_status,
            e.status,
            e.hire_date,
            d.department_name,
            des.designation_name,
            pr.project_name,
            COALESCE(a.attendance_count, 0) as total_attendance,
            COALESCE(l.leaves_count, 0) as total_leaves,
            COALESCE(p.payrolls_count, 0) as total_payrolls
        " . $baseFrom . $searchQuery . "
        ORDER BY $sortCol $orderDir, e.employee_id $orderDir
        LIMIT :res_limit OFFSET :res_offset
    ";
    
    $stmt = $pdo->prepare($sql);
    
    // Bind search params
    foreach ($searchParams as $key => $val) {
        $stmt->bindValue($key, $val, PDO::PARAM_STR);
    }
    
    // Bind Limit/Offset using integers
    $stmt->bindValue(':res_limit', (int)$length, PDO::PARAM_INT);
    $stmt->bindValue(':res_offset', (int)$start, PDO::PARAM_INT);
    
    $stmt->execute();
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Format JSON Response
    $data_rows = [];
    foreach ($employees as $emp) {
        
        // Status Badge Logic
        $statusClass = 'secondary';
        $statusLabel = ucfirst($emp['employment_status']);
        
        switch ($emp['employment_status']) {
            case 'active': $statusClass = 'success'; break;
            case 'probation': $statusClass = 'warning'; break;
            case 'contract': $statusClass = 'info'; break;
            case 'on_leave': $statusClass = 'primary'; break;
            case 'resigned': $statusClass = 'danger'; break;
            case 'terminated': $statusClass = 'dark'; break;
            default: $statusClass = 'secondary'; break;
        }
        $statusHtml = "<span class='badge bg-{$statusClass}'>{$statusLabel}</span>";
        
        // Date Logic
        $joined = ($emp['hire_date']) ? date('d M Y', strtotime($emp['hire_date'])) : '-';
        
        // Actions Logic (using getUrl if possible, or fallback manually)
        // We assume getUrl is available via helpers.php -> which is required via roots.php
        $detailsUrl       = function_exists('getUrl') ? getUrl('employee_details') . "?id=" . $emp['employee_id'] : "employee_details.php?id=" . $emp['employee_id'];
        $empStatementUrl  = function_exists('getUrl') ? getUrl('employee_statement') . "?employee_id=" . $emp['employee_id'] : "employee_statement.php?employee_id=" . $emp['employee_id'];
        
        $actions = "
            <div class='dropdown'>
                <button class='btn btn-sm btn-light border shadow-sm dropdown-toggle action-btn-premium' type='button' data-bs-toggle='dropdown' aria-expanded='false'>
                    <i class='bi bi-gear-fill text-primary'></i>
                </button>
                <ul class='dropdown-menu dropdown-menu-end shadow border-0 py-2' style='border-radius: 12px;'>
                    <li>
                        <a class='dropdown-item py-2' href='{$detailsUrl}'>
                            <i class='bi bi-person-badge-fill text-primary me-2'></i> <strong>View Details</strong>
                        </a>
                    </li>
                    <li><hr class='dropdown-divider'></li>
                    <li>
                        <a class='dropdown-item py-2' href='#' onclick='editEmployee({$emp['employee_id']}); return false;'>
                            <i class='bi bi-pencil-square text-warning me-2'></i> Edit Profile
                        </a>
                    </li>
                    <li>
                        <a class='dropdown-item py-2 rounded' href='{$empStatementUrl}'>
                            <i class='bi bi-file-earmark-text text-primary me-2'></i> View Account
                        </a>
                    </li>
        ";

        // Inactivate is a status change, not a delete — same authorization
        // boundary as the old Delete action had (canDelete('employees')).
        $canInactivate = isAdmin() || canDelete('employees');
        if ($canInactivate && ($emp['status'] ?? null) === 'active') {
            $empNameJs = addslashes(trim($emp['first_name'] . ' ' . $emp['last_name']));
            $actions .= "
                <li><hr class='dropdown-divider'></li>
                <li>
                    <a class='dropdown-item py-2 text-danger' href='#' onclick=\"confirmInactivate({$emp['employee_id']}, '{$empNameJs}'); return false;\">
                        <i class='bi bi-person-dash me-2'></i> Inactivate
                    </a>
                </li>
            ";
        }
        $actions .= "
                </ul>
            </div>
        ";
        
        $data_rows[] = [
            $emp['employee_number'],
            caseFormat($emp['first_name'] . ' ' . $emp['last_name']),
            !empty($emp['department_name']) ? caseFormat($emp['department_name']) : '-',
            !empty($emp['designation_name']) ? caseFormat($emp['designation_name']) : '-',
            !empty($emp['project_name']) ? caseFormat($emp['project_name']) : t('General'),
            $statusHtml,
            $emp['total_attendance'],
            $emp['total_leaves'],
            $emp['total_payrolls'],
            $joined,
            $actions
        ];
    }
    
    echo json_encode([
        'draw' => $draw,
        'recordsTotal' => $totalRecords,
        'recordsFiltered' => $filteredRecords,
        'data' => $data_rows
    ]);
    
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode([
        'error' => strtr(t('Database error: {0}'), ['{0}' => $e->getMessage()])
    ]);
}
?>
