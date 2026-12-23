<?php
// Include roots configuration
require_once __DIR__ . '/../../../roots.php';

// Enforce permission BEFORE any output
autoEnforcePermission('employees');

// Fetch company settings for print header
$c_name = getSetting('company_name', 'BMS');
$c_logo = getSetting('company_logo', '');

// Include the header
includeHeader();

logActivity($pdo, $_SESSION['user_id'], 'View employees', 'User viewed the employees management list');

// Permission flags for UI elements
$can_edit_employees = isAdmin() || canEdit('employees');

// ── Project context (clean deep-link from Project Details) ───────────────────
// Arriving as ?project=<id>&back=<tab> pre-selects & locks the project, shows a
// "Back to Project" affordance, and returns there after save — mirroring the
// Purchase Order create/edit pattern. The return URL is rebuilt server-side from
// the project id + short tab key, so the address bar stays clean.
$proj_ctx_id     = (projectsModuleActive() && isset($_GET['project'])) ? intval($_GET['project']) : 0;
$proj_ctx_back   = preg_replace('/[^a-z0-9\-]/', '', strtolower($_GET['back'] ?? ''));
$proj_ctx_name   = '';
$proj_ctx_return = '';
if ($proj_ctx_id > 0) {
    $pcs = $pdo->prepare("SELECT project_name FROM projects WHERE project_id = ?");
    $pcs->execute([$proj_ctx_id]);
    $proj_ctx_name   = $pcs->fetchColumn() ?: '';
    $proj_ctx_tab    = $proj_ctx_back !== '' ? $proj_ctx_back : 'staff';
    $proj_ctx_return = getUrl('project_view') . '?id=' . $proj_ctx_id . '&tab=' . $proj_ctx_tab;
}


// Get departments
$departments = $pdo->query("SELECT * FROM departments WHERE status = 'active' ORDER BY department_name")->fetchAll(PDO::FETCH_ASSOC);

// Get designations
$designations = $pdo->query("SELECT * FROM designations WHERE status = 'active' ORDER BY designation_name")->fetchAll(PDO::FETCH_ASSOC);

// Get employment types
$employment_types = $pdo->query("SELECT * FROM employment_types WHERE status = 'active' ORDER BY type_name")->fetchAll(PDO::FETCH_ASSOC);

$url_project_id = $_GET['project_id'] ?? null;

// Projects dropdown — admins see all active; non-admins see only their assigned projects
$projects = [];
if (projectsModuleActive()) {
    if (isAdmin()) {
        $projects = $pdo->query("SELECT project_id, project_name FROM projects WHERE status NOT IN ('completed', 'cancelled') ORDER BY project_name")->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $assigned = array_filter(array_map('intval', $_SESSION['scope']['projects'] ?? []));
        if (!empty($assigned)) {
            $ph = implode(',', array_fill(0, count($assigned), '?'));
            $pstmt = $pdo->prepare("SELECT project_id, project_name FROM projects WHERE status NOT IN ('completed','cancelled') AND project_id IN ($ph) ORDER BY project_name");
            $pstmt->execute($assigned);
            $projects = $pstmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

// Warehouses for the optional Project -> Warehouse cascade (same rule as
// Procurement/Sales — see core/warehouse_scope.php): project selected shows
// only that project's warehouses; no project shows only unassigned ones.
require_once ROOT_DIR . '/core/warehouse_scope.php';
$emp_warehouses = warehousesForSelect($pdo);

// Fetch employees with additional data
$query = "
    SELECT 
        e.*,
        d.department_name,
        des.designation_name,
        pr.project_name,
        et.type_name as employment_type,
        u1.username as created_by_name,
        u2.username as updated_by_name,
        COUNT(DISTINCT a.attendance_id) as total_attendance,
        COUNT(DISTINCT l.leave_id) as total_leaves,
        COUNT(DISTINCT p.payroll_id) as total_payrolls
    FROM employees e
    LEFT JOIN departments d ON e.department_id = d.department_id
    LEFT JOIN designations des ON e.designation_id = des.designation_id
    LEFT JOIN employment_types et ON e.employment_type_id = et.type_id
    LEFT JOIN projects pr ON e.project_id = pr.project_id
    LEFT JOIN attendance a ON e.employee_id = a.employee_id
    LEFT JOIN leaves l ON e.employee_id = l.employee_id
    LEFT JOIN payroll p ON e.employee_id = p.employee_id
    LEFT JOIN users u1 ON e.created_by = u1.user_id
    LEFT JOIN users u2 ON e.updated_by = u2.user_id
    WHERE e.status = 'active'" . scopeFilterSqlNullable('project', 'e') . "
    GROUP BY e.employee_id
    ORDER BY e.first_name, e.last_name ASC
";

$stmt = $pdo->query($query);
$employees = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate statistics
$total_employees = count($employees);
$active_employees = array_filter($employees, function($employee) {
    return $employee['employment_status'] == 'active';
});
$on_leave_employees = array_filter($employees, function($employee) {
    return $employee['employment_status'] == 'on_leave';
});
$probation_employees = array_filter($employees, function($employee) {
    return $employee['employment_status'] == 'probation';
});
$contract_employees = array_filter($employees, function($employee) {
    return $employee['employment_status'] == 'contract';
});

// Suggested next employee number (company format, e.g. BFS-EMP-0001). This is a
// preview only — peekNextCode() does NOT advance the sequence; the real number is
// allocated at save in api/add_employee.php.
require_once __DIR__ . '/../../../core/code_generator.php';
$next_employee_number = peekNextCode($pdo, 'EMP');

// Helper functions removed, now in helpers.php
?>

<div class="container-fluid mt-4">
    <!-- Print Header -->
    <div class="d-none d-print-block text-center mb-1" id="printHeader" style="margin-top: -20px !important;">
       
        <h2 style="color: #495057; font-weight: 600; text-transform: uppercase; margin: 2px 0; font-size: 12pt; letter-spacing: 1px;"><?= htmlspecialchars(t('EMPLOYEE RECORDS REPORT')) ?></h2>
        <p style="color: #6c757d; margin: 0; font-size: 8pt;"><?= htmlspecialchars(t('Generated on:')) ?> <?= date('F j, Y, g:i a') ?></p>
        <div style="border-bottom: 2px solid #0d6efd; margin-top: 5px; margin-bottom: 10px;"></div>
    </div>

    <!-- Print Summary Cards -->
    <div class="d-none d-print-block">
        <div class="row g-3 mb-4">
            <div class="col-3">
                <div style="border: 1px solid #dee2e6; padding: 12px; border-radius: 8px; text-align: center;">
                    <p style="color: #666; font-size: 9pt; text-transform: uppercase; margin-bottom: 5px; font-weight: 600;"><?= htmlspecialchars(t('Total Employees')) ?></p>
                    <h3 style="color: #333; font-weight: 800; margin: 0; font-size: 16pt;"><?= $total_employees ?></h3>
                </div>
            </div>
            <div class="col-3">
                <div style="border: 1px solid #dee2e6; padding: 12px; border-radius: 8px; text-align: center;">
                    <p style="color: #666; font-size: 9pt; text-transform: uppercase; margin-bottom: 5px; font-weight: 600;"><?= htmlspecialchars(t('Active Staff')) ?></p>
                    <h3 style="color: #333; font-weight: 800; margin: 0; font-size: 16pt;"><?= count($active_employees) ?></h3>
                </div>
            </div>
            <div class="col-3">
                <div style="border: 1px solid #dee2e6; padding: 12px; border-radius: 8px; text-align: center;">
                    <p style="color: #666; font-size: 9pt; text-transform: uppercase; margin-bottom: 5px; font-weight: 600;"><?= htmlspecialchars(t('On Leave')) ?></p>
                    <h3 style="color: #333; font-weight: 800; margin: 0; font-size: 16pt;"><?= count($on_leave_employees) ?></h3>
                </div>
            </div>
            <div class="col-3">
                <div style="border: 1px solid #dee2e6; padding: 12px; border-radius: 8px; text-align: center;">
                    <p style="color: #666; font-size: 9pt; text-transform: uppercase; margin-bottom: 5px; font-weight: 600;"><?= htmlspecialchars(t('Probation')) ?></p>
                    <h3 style="color: #333; font-weight: 800; margin: 0; font-size: 16pt;"><?= count($probation_employees) ?></h3>
                </div>
            </div>
        </div>
    </div>

    <!-- Breadcrumbs -->
    <nav aria-label="breadcrumb" class="mb-3 d-print-none">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?= getUrl('dashboard') ?>"><?= htmlspecialchars(t('Dashboard')) ?></a></li>
            <li class="breadcrumb-item"><a href="#"><?= htmlspecialchars(t('Operations')) ?></a></li>
            <li class="breadcrumb-item active"><?= htmlspecialchars(t('Employee Management')) ?></li>
        </ol>
    </nav>

    <!-- Page Header -->
    <div class="row mb-4 d-print-none">
        <div class="col-12">
            <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
                <div>
                    <h2 class="fw-bold text-dark mb-1"><i class="bi bi-people-fill text-primary"></i> <?= htmlspecialchars(t('Employee Management')) ?></h2>
                    <p class="text-muted mb-0"><?= htmlspecialchars(t('Professional management of employee records and payroll')) ?></p>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <?php if ($can_edit_employees): ?>
                    <button type="button" class="btn btn-primary px-4 shadow-sm action-btn-premium flex-grow-1 flex-md-grow-0" data-bs-toggle="modal" data-bs-target="#addEmployeeModal" style="font-weight: 600;">
                        <i class="bi bi-person-plus-fill me-1"></i> <?= htmlspecialchars(t('Add Employee')) ?>
                    </button>
                    <?php endif; ?>
                    <a href="<?= getUrl('employee_report') ?>" class="btn btn-outline-primary px-4 shadow-sm action-btn-premium flex-grow-1 flex-md-grow-0" style="font-weight: 600;">
                        <i class="bi bi-graph-up-arrow me-1"></i> <?= htmlspecialchars(t('Reports')) ?>
                    </a>
                    <a href="<?= getUrl('inactive_employees') ?>" class="btn btn-outline-secondary px-4 shadow-sm action-btn-premium flex-grow-1 flex-md-grow-0" style="font-weight: 600;">
                        <i class="bi bi-person-x me-1"></i> <?= htmlspecialchars(t('Inactive Employees')) ?>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <!-- Statistics Cards -->
    <div class="row mb-4 d-print-none">
        <div class="col-md-3 mb-3">
            <div class="card custom-stat-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4 class="mb-0"><?= $total_employees ?></h4>
                            <p class="mb-0"><?= htmlspecialchars(t('Total Employees')) ?></p>
                        </div>
                        <div class="align-self-center">
                            <i class="bi bi-people-fill" style="font-size: 2rem;"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 mb-3">
            <div class="card custom-stat-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4 class="mb-0"><?= count($active_employees) ?></h4>
                            <p class="mb-0"><?= htmlspecialchars(t('Active Staff')) ?></p>
                        </div>
                        <div class="align-self-center">
                            <i class="bi bi-person-check-fill" style="font-size: 2rem;"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 mb-3">
            <div class="card custom-stat-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4 class="mb-0"><?= count($on_leave_employees) ?></h4>
                            <p class="mb-0"><?= htmlspecialchars(t('On Leave')) ?></p>
                        </div>
                        <div class="align-self-center">
                            <i class="bi bi-calendar2-range-fill" style="font-size: 2rem;"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 mb-3">
            <div class="card custom-stat-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between">
                        <div>
                            <h4 class="mb-0"><?= count($probation_employees) ?></h4>
                            <p class="mb-0"><?= htmlspecialchars(t('Probation')) ?></p>
                        </div>
                        <div class="align-self-center">
                            <i class="bi bi-clock-fill" style="font-size: 2rem;"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php
    // Exact list opened from an HR Dashboard number (api/get_employees.php applies the same rules).
    $emp_link_filter = [];
    $emp_link_labels = [];
    $empStatusLabels = ['active' => 'Permanent', 'contract' => 'Contract', 'probation' => 'Probation'];
    if (isset($empStatusLabels[$_GET['employment_status'] ?? ''])) {
        $emp_link_filter['employment_status'] = $_GET['employment_status'];
        $emp_link_labels[] = $empStatusLabels[$_GET['employment_status']];
    }
    $probLabels = ['overdue' => 'Probation ended, no decision', 'nodate' => 'On probation, no end date', 'ending30' => 'Probation ends within 30 days'];
    if (isset($probLabels[$_GET['probation'] ?? ''])) {
        $emp_link_filter['probation'] = $_GET['probation'];
        $emp_link_labels[] = $probLabels[$_GET['probation']];
    }
    $qDept = (string)($_GET['department'] ?? '');
    if ($qDept === 'none') {
        $emp_link_filter['department'] = 'none';
        $emp_link_labels[] = 'No department';
    } elseif (ctype_digit($qDept)) {
        foreach ($departments as $dRow) {
            if ((int)$dRow['department_id'] === (int)$qDept) {
                $emp_link_filter['department'] = (string)(int)$qDept;
                $emp_link_labels[] = 'Department: ' . caseFormat($dRow['department_name']);
            }
        }
    }
    if (preg_match('/^\d{4}$/', (string)($_GET['joined_year'] ?? ''))) {
        $emp_link_filter['joined_year'] = $_GET['joined_year'];
        $emp_link_labels[] = 'Joined in ' . $_GET['joined_year'];
    }
    ?>
    <?php if ($emp_link_labels): ?>
    <div class="alert d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3" style="background:#e7f0ff;border:1px solid #b6ccfe;color:#084298;" id="empLinkFilter">
        <span><i class="bi bi-funnel-fill me-1"></i> <?= htmlspecialchars(t('Showing:')) ?> <strong><?= htmlspecialchars(implode(' · ', $emp_link_labels)) ?></strong></span>
        <a href="<?= getUrl('employees') ?>" class="btn btn-sm btn-outline-primary"><?= htmlspecialchars(t('Show all employees')) ?></a>
    </div>
    <?php endif; ?>
    <script>const EMP_LINK_FILTER = <?= json_encode((object)$emp_link_filter) ?>;</script>

    <!-- Filters Card -->
    <div class="card mb-4 d-print-none border-0 shadow-sm">
        <div class="card-header bg-light border-bottom">
            <h6 class="mb-0 fw-bold"><i class="bi bi-funnel"></i> <?= htmlspecialchars(t('Filters & Search')) ?></h6>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-xl-2 col-md-4 col-sm-6">
                    <label class="form-label small fw-bold text-muted"><?= t('Employment Status') ?></label>
                    <select class="form-select border-0 shadow-sm select2-static" id="statusFilter" style="border-radius: 8px;">
                        <option value=""><?= htmlspecialchars(t('All Status')) ?></option>
                        <option value="active"><?= htmlspecialchars(t('Active')) ?></option>
                        <option value="probation"><?= htmlspecialchars(t('Probation')) ?></option>
                        <option value="contract"><?= htmlspecialchars(t('Contract')) ?></option>
                        <option value="on_leave"><?= htmlspecialchars(t('On Leave')) ?></option>
                        <option value="terminated"><?= htmlspecialchars(t('Terminated')) ?></option>
                        <option value="resigned"><?= htmlspecialchars(t('Resigned')) ?></option>
                    </select>
                </div>
                <div class="col-xl-2 col-md-4 col-sm-6">
                    <label class="form-label small fw-bold text-muted"><?= t('Department') ?></label>
                    <select class="form-select border-0 shadow-sm select2-static" id="departmentFilter" style="border-radius: 8px;">
                        <option value=""><?= htmlspecialchars(t('All Departments')) ?></option>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?= $dept['department_id'] ?>"><?= caseFormat($dept['department_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-xl-2 col-md-4 col-sm-6">
                    <label class="form-label small fw-bold text-muted"><?= t('Designation') ?></label>
                    <select class="form-select border-0 shadow-sm select2-static" id="designationFilter" style="border-radius: 8px;">
                        <option value=""><?= htmlspecialchars(t('All Designations')) ?></option>
                        <?php foreach ($designations as $designation): ?>
                            <option value="<?= $designation['designation_id'] ?>"><?= caseFormat($designation['designation_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-xl-2 col-md-4 col-sm-6">
                    <label class="form-label small fw-bold text-muted"><?= t('Employment Type') ?></label>
                    <select class="form-select border-0 shadow-sm select2-static" id="employmentTypeFilter" style="border-radius: 8px;">
                        <option value=""><?= htmlspecialchars(t('All Types')) ?></option>
                        <?php foreach ($employment_types as $type): ?>
                            <option value="<?= $type['type_id'] ?>"><?= caseFormat($type['type_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-xl-4 col-md-8 col-sm-12 d-flex align-items-end gap-2">
                    <button type="button" class="btn btn-primary flex-grow-1 shadow-sm" onclick="applyFilters()" style="border-radius: 8px;">
                        <i class="bi bi-filter"></i> <span class="d-none d-sm-inline"><?= htmlspecialchars(t('Apply Filters')) ?></span><span class="d-inline d-sm-none"><?= htmlspecialchars(t('Apply')) ?></span>
                    </button>
                    <button type="button" class="btn btn-outline-secondary px-3 shadow-sm" onclick="clearFilters()" style="border-radius: 8px;">
                        <i class="bi bi-arrow-clockwise"></i> <?= htmlspecialchars(t('Clear')) ?>
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Actions Bar -->
    <div class="mb-4 d-print-none">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
            <div class="d-flex flex-wrap align-items-center gap-3 flex-grow-1 flex-md-grow-0">
                <!-- Export Group -->
                <div class="btn-group shadow-sm bg-white" style="border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden;">
                    <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="printEmployees()" style="background: #fff; color: #444;">
                        <i class="bi bi-printer text-primary me-1"></i> <span class="d-none d-sm-inline"><?= htmlspecialchars(t('Print')) ?></span>
                    </button>
                    <div style="width: 1px; background: #eee; height: 24px; margin-top: 6px;"></div>
                    <button type="button" class="btn btn-white fw-medium px-3 border-0" onclick="exportEmployees()" style="background: #fff; color: #444;">
                        <i class="bi bi-file-earmark-spreadsheet text-success me-1"></i> <span class="d-none d-sm-inline"><?= t('Excel') ?></span>
                    </button>
                    <?php if ($can_edit_employees): ?>
                    <div style="width: 1px; background: #eee; height: 24px; margin-top: 6px;"></div>
                    <button type="button" class="btn btn-white fw-medium px-3 border-0" data-bs-toggle="modal" data-bs-target="#importEmployeesModal" style="background: #fff; color: #444;">
                        <i class="bi bi-upload text-info me-1"></i> <span class="d-none d-md-inline"><?= htmlspecialchars(t('Import')) ?></span>
                    </button>
                    <?php endif; ?>
                </div>
                
                <!-- Pagesize Group -->
                <div class="d-flex align-items-center bg-white shadow-sm px-3 py-1" style="border: 1px solid #dee2e6; border-radius: 8px;">
                    <span class="small text-muted me-2 d-none d-md-inline"><i class="bi bi-list-ol"></i> <?= htmlspecialchars(t('Show:')) ?></span>
                    <select class="form-select form-select-sm border-0 fw-bold p-0" style="width: 50px; box-shadow: none; background: transparent;" onchange="$('#employeesTable').DataTable().page.len(this.value).draw();">
                        <option value="10">10</option>
                        <option value="25" selected>25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                        <option value="-1"><?= htmlspecialchars(t('All')) ?></option>
                    </select>
                </div>

                <!-- Search Group -->
                <div class="input-group input-group-sm shadow-sm flex-grow-1" style="min-width: 200px; max-width: 300px; border-radius: 8px; overflow: hidden; border: 1px solid #dee2e6;">
                    <span class="input-group-text bg-white border-0"><i class="bi bi-search text-muted"></i></span>
                    <input type="text" class="form-control border-0 p-2" id="searchEmployees" placeholder="<?= t('Search employees...') ?>" onkeyup="$('#employeesTable').DataTable().search(this.value).draw();">
                </div>
            </div>

            <!-- View Toggle & Badge -->
            <div class="d-flex align-items-center gap-2 ms-auto ms-md-0">
                <div class="btn-group shadow-sm bg-white d-none d-md-flex" style="border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden;">
                    <button type="button" id="btn-table-view" class="btn btn-white fw-medium px-3 border-0" onclick="toggleView('table')" style="background: #fff; color: #444;">
                        <i class="bi bi-list-task text-primary"></i> <span class="d-none d-xl-inline"><?= htmlspecialchars(t('List')) ?></span>
                    </button>
                    <div style="width: 1px; background: #eee; height: 24px; margin-top: 6px;"></div>
                    <button type="button" id="btn-card-view" class="btn btn-white fw-medium px-3 border-0" onclick="toggleView('card')" style="background: #fff; color: #444;">
                        <i class="bi bi-grid-3x3-gap text-primary"></i> <span class="d-none d-xl-inline"><?= htmlspecialchars(t('Card')) ?></span>
                    </button>
                </div>
                <span class="badge bg-success-soft text-success border border-success px-3 py-2 fs-6 rounded-pill d-none d-sm-inline">
                    <i class="bi bi-people-fill me-1"></i> <?= $total_employees ?> <?= t('Employees') ?>
                </span>
            </div>
        </div>
    </div>

    <!-- Employees Table -->
    <div class="card border-0 shadow-sm print-flow-card">
        <div class="card-header bg-white py-3 border-bottom d-print-none">
            <h5 class="mb-0 fw-bold"><?= t('Employees List') ?></h5>
        </div>
        <div class="card-body">
            <div id="form-message" class="mb-3"></div>
            
            <?php if (!empty($employees)): // Show table/cards if employees exist ?>
                <!-- Table View -->
                <div id="tableView" class="table-responsive w-100">
                    <table data-print-band="always" id="employeesTable" class="table table-striped table-hover align-middle" style="width: 100%;" width="100%">
                        <thead>
                            <tr>
                                <th style="width: 50px;"><?= t('S/NO') ?></th>
                                <th><?= t('Employee #') ?></th>
                                <th><?= t('Name') ?></th>
                                <th><?= t('Department') ?></th>
                                <th><?= t('Designation') ?></th>
                                <th><?= t('Project') ?></th>
                                <th><?= t('Status') ?></th>
                                <th><?= t('Attendance') ?></th>
                                <th><?= t('Leaves') ?></th>
                                <th><?= t('Payrolls') ?></th>
                                <th><?= t('Joined') ?></th>
                                <th class="text-end"><?= t('Actions') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <!-- Data loaded via AJAX -->
                        </tbody>
                        <tbody>
                            <!-- Data loaded via AJAX -->
                        </tbody>
                        <tfoot>
                            <!-- Spacer to prevent data hidden behind fixed footer in print -->
                            <tr class="d-none d-print-table-row" style="height: 80px; border: none !important;">
                                <td colspan="12" style="border: none !important;"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
                
                <!-- Card View (Hidden by default) -->
                <div id="cardView" class="row d-none" data-bms-card-pager="25">
                    <?php foreach ($employees as $employee): ?>
                    <div class="col-xl-3 col-lg-4 col-md-6 mb-3 employee-card" 
                         data-status="<?= $employee['employment_status'] ?>" 
                         data-dept="<?= $employee['department_id'] ?>" 
                         data-designation="<?= $employee['designation_id'] ?>" 
                         data-type="<?= $employee['employment_type_id'] ?>"
                         data-name="<?= strtolower(safe_output($employee['first_name'] . ' ' . $employee['last_name'])) ?>">
                        <div class="card h-100">
                            <div class="card-header d-flex justify-content-between align-items-center">
                                <div>
                                    <h6 class="mb-0"><?= caseFormat($employee['first_name'] . ' ' . $employee['last_name']) ?></h6>
                                    <small class="text-muted"><?= caseFormat($employee['employee_number']) ?></small>
                                </div>
                                <span class="badge bg-<?= get_status_badge($employee['employment_status']) ?>">
                                    <?= ucfirst(substr($employee['employment_status'], 0, 1)) ?>
                                </span>
                            </div>
                            <div class="card-body">
                                <div class="text-center mb-3">
                                    <div class="avatar-placeholder bg-primary text-white rounded-circle d-inline-flex align-items-center justify-content-center" style="width: 80px; height: 80px; font-size: 2rem;">
                                        <?= strtoupper(substr($employee['first_name'], 0, 1) . substr($employee['last_name'], 0, 1)) ?>
                                    </div>
                                </div>
                                
                                <div class="mb-2 text-center">
                                    <strong><?= caseFormat($employee['designation_name']) ?></strong><br>
                                    <small class="text-muted"><?= caseFormat($employee['department_name']) ?></small>
                                    <?php if ($employee['project_name']): ?>
                                    <div class="mt-1"><small class="badge bg-light-soft text-primary border border-primary-subtle" style="font-size: 0.65rem;"><i class="bi bi-briefcase me-1"></i><?= caseFormat($employee['project_name']) ?></small></div>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="mb-2">
                                    <?php if (!empty($employee['email'])): ?>
                                    <small><i class="bi bi-envelope"></i> <?= caseFormat($employee['email']) ?></small><br>
                                    <?php endif; ?>
                                    <?php if (!empty($employee['phone'])): ?>
                                    <small><i class="bi bi-telephone"></i> <?= caseFormat($employee['phone']) ?></small>
                                    <?php endif; ?>
                                </div>
                                
                                <div class="mb-2">
                                    <small><i class="bi bi-calendar"></i> 
                                        <?= htmlspecialchars(t('Hired:')) ?> <?= date('d M Y', strtotime($employee['hire_date'])) ?>
                                    </small>
                                </div>
                                
                                <div class="mb-3">
                                    <small class="text-success">
                                        <i class="bi bi-cash"></i> <?= htmlspecialchars(t('Salary:')) ?> <?= format_currency($employee['basic_salary'] ?? 0) ?>
                                    </small>
                                </div>
                                
                                <div class="d-flex justify-content-between mt-3">
                                    <div class="text-center">
                                        <div class="badge bg-primary"><?= $employee['total_attendance'] ?? 0 ?></div>
                                        <br>
                                        <small><?= htmlspecialchars(t('Attendance')) ?></small>
                                    </div>
                                    <div class="text-center">
                                        <div class="badge bg-info"><?= $employee['total_leaves'] ?? 0 ?></div>
                                        <br>
                                        <small><?= htmlspecialchars(t('Leaves')) ?></small>
                                    </div>
                                    <div class="text-center">
                                        <div class="badge bg-success"><?= $employee['total_payrolls'] ?? 0 ?></div>
                                        <br>
                                        <small><?= htmlspecialchars(t('Payrolls')) ?></small>
                                    </div>
                                </div>
                            </div>
                            <div class="card-footer bg-white" style="padding: 6px 8px;">
                                <div style="display:flex; flex-wrap:nowrap; gap:4px;">
                                     <a href="<?= getUrl('employee_details') ?>?id=<?= $employee['employee_id'] ?>" class="btn btn-sm btn-outline-primary" title="<?= htmlspecialchars(t('View Details')) ?>" style="flex:1; min-width:0; padding:3px 4px; font-size:0.72rem;">
                                         <i class="bi bi-eye"></i>
                                     </a>
                                     <?php if ($can_edit_employees): ?>
                                     <button class="btn btn-sm btn-outline-warning" onclick="editEmployee(<?= $employee['employee_id'] ?>)" title="<?= htmlspecialchars(t('Edit')) ?>" style="flex:1; min-width:0; padding:3px 4px; font-size:0.72rem;">
                                         <i class="bi bi-pencil"></i>
                                     </button>
                                     <?php endif; ?>
                                     <a href="<?= getUrl('employee_statement') ?>?employee_id=<?= $employee['employee_id'] ?>" class="btn btn-sm btn-outline-primary" title="<?= htmlspecialchars(t('View Account')) ?>" style="flex:1; min-width:0; padding:3px 4px; font-size:0.72rem;">
                                         <i class="bi bi-file-earmark-text"></i>
                                     </a>
                                 </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="text-center py-5">
                    <i class="bi bi-people" style="font-size: 4rem; color: #6c757d;"></i>
                    <h4 class="mt-3 text-muted"><?= t('No Employees Found') ?></h4>
                    <p class="text-muted"><?= htmlspecialchars(t('Get started by adding your first employee.')) ?></p>
                    <?php if ($can_edit_employees): ?>
                    <button type="button" class="btn btn-primary mt-2" data-bs-toggle="modal" data-bs-target="#addEmployeeModal">
                        <i class="bi bi-plus-circle"></i> <?= htmlspecialchars(t('Add Your First Employee')) ?>
                    </button>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

   
</div>

<!-- Add Employee Modal -->
<?php if ($can_edit_employees): ?>
<div class="modal fade" id="addEmployeeModal" tabindex="-1" aria-modal="true" role="dialog" aria-labelledby="addEmployeeModalLabel">
    <div class="modal-dialog modal-xl">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="addEmployeeModalLabel">
                    <i class="bi bi-plus-circle"></i> <?= htmlspecialchars(t('Add New Employee')) ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <form id="addEmployeeForm">
                <input type="hidden" id="employee_id" name="employee_id" value="">
                <div class="modal-body">
                    <div id="add-employee-message" class="mb-3"></div>
                    <?php if ($proj_ctx_id > 0): ?>
                    <div class="alert alert-info d-flex align-items-center justify-content-between flex-wrap gap-2 py-2 px-3 mb-3">
                        <span class="small mb-0"><i class="bi bi-diagram-3 me-1"></i><?= htmlspecialchars(t('Adding to project:')) ?> <strong><?= caseFormat($proj_ctx_name) ?></strong></span>
                        <a href="<?= htmlspecialchars($proj_ctx_return) ?>" class="btn btn-outline-primary btn-sm text-nowrap">
                            <i class="bi bi-arrow-left me-1"></i> <?= htmlspecialchars(t('Back to Project')) ?>
                        </a>
                    </div>
                    <?php endif; ?>
                    
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 id="stepIndicator" class="text-primary fw-bold mb-0"><?= t('Step 1 of 5: Personal Info') ?></h6>
                        <div class="progress" style="width: 200px; height: 10px;">
                            <div id="wizardProgressBar" class="progress-bar bg-success" role="progressbar" style="width: 20%;" aria-valuenow="20" aria-valuemin="0" aria-valuemax="100"></div>
                        </div>
                    </div>

                    <div id="wizardStepsContainer">
                        <!-- Personal Information Tab -->
                        <div class="wizard-step" id="step-0" style="display:block;">
                            <div class="row">
                                <div class="col-12 mb-3 text-center">
                                    <label class="form-label d-block"><?= t('Profile Photo') ?></label>
                                    <div class="rounded-circle bg-light d-flex align-items-center justify-content-center mx-auto mb-2" style="width:110px;height:110px;overflow:hidden;">
                                        <img id="photo_preview_img" src="" class="w-100 h-100 d-none" style="object-fit:cover;" alt="<?= htmlspecialchars(t('Profile photo preview')) ?>">
                                        <i id="photo_preview_icon" class="bi bi-person-fill" style="font-size:3.5rem;color:#adb5bd;"></i>
                                    </div>
                                    <input type="file" class="form-control form-control-sm mx-auto" style="max-width:280px;" id="photo_file" name="photo_file" accept=".jpg,.jpeg,.png,.gif,.webp">
                                    <div class="form-text"><?= htmlspecialchars(t('JPG, PNG, GIF or WEBP — max 2MB')) ?></div>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="first_name" class="form-label"><?= htmlspecialchars(t('First Name')) ?> <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="first_name" name="first_name" required placeholder="<?= t('Enter first name') ?>">
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="middle_name" class="form-label"><?= t('Middle Name') ?></label>
                                    <input type="text" class="form-control" id="middle_name" name="middle_name" placeholder="<?= t('Enter middle name') ?>">
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="last_name" class="form-label"><?= htmlspecialchars(t('Last Name')) ?> <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="last_name" name="last_name" required placeholder="<?= t('Enter last name') ?>">
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="gender" class="form-label"><?= htmlspecialchars(t('Gender')) ?> <span class="text-danger">*</span></label>
                                    <select class="form-select select2-static" id="gender" name="gender" required>
                                        <option value=""><?= htmlspecialchars(t('Select Gender')) ?></option>
                                        <option value="male"><?= htmlspecialchars(t('Male')) ?></option>
                                        <option value="female"><?= htmlspecialchars(t('Female')) ?></option>
                                        <option value="other"><?= htmlspecialchars(t('Other')) ?></option>
                                    </select>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="date_of_birth" class="form-label"><?= htmlspecialchars(t('Date of Birth')) ?> <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control" id="date_of_birth" name="date_of_birth" required>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="marital_status" class="form-label"><?= t('Marital Status') ?></label>
                                    <select class="form-select select2-static" id="marital_status" name="marital_status">
                                        <option value=""><?= htmlspecialchars(t('Select Status')) ?></option>
                                        <option value="single"><?= htmlspecialchars(t('Single')) ?></option>
                                        <option value="married"><?= htmlspecialchars(t('Married')) ?></option>
                                        <option value="divorced"><?= htmlspecialchars(t('Divorced')) ?></option>
                                        <option value="widowed"><?= htmlspecialchars(t('Widowed')) ?></option>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="national_id" class="form-label"><?= t('National ID Number') ?></label>
                                    <input type="text" class="form-control" id="national_id" name="national_id" placeholder="<?= t('National ID') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="passport_number" class="form-label"><?= t('Passport Number') ?></label>
                                    <input type="text" class="form-control" id="passport_number" name="passport_number" placeholder="<?= t('Passport number') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="notes" class="form-label"><?= t('Personal Notes') ?></label>
                                    <textarea class="form-control" id="notes" name="notes" rows="2" placeholder="<?= t('Any personal notes about employee') ?>"></textarea>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Employment Details Step -->
                        <div class="wizard-step" id="step-1" style="display:none;">
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="employee_number" class="form-label"><?= htmlspecialchars(t('Employee Number')) ?> <span class="text-muted small"><?= htmlspecialchars(t('(Auto-generated)')) ?></span> <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control bg-light" id="employee_number" name="employee_number" required value="<?= $next_employee_number ?>" readonly>
                                    <p class="text-muted small mb-0"><i class="bi bi-info-circle me-1"></i> <?= htmlspecialchars(t('Unique code automatically assigned by system')) ?></p>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="hire_date" class="form-label"><?= htmlspecialchars(t('Hire Date')) ?> <span class="text-danger">*</span></label>
                                    <input type="date" class="form-control" id="hire_date" name="hire_date" required value="<?= date('Y-m-d') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="department_id" class="form-label"><?= htmlspecialchars(t('Department')) ?> <span class="text-danger">*</span></label>
                                    <select class="form-select select2-static" id="department_id" name="department_id" required>
                                        <option value=""><?= htmlspecialchars(t('Select Department')) ?></option>
                                        <?php foreach ($departments as $dept): ?>
                                        <option value="<?= $dept['department_id'] ?>"><?= caseFormat($dept['department_name']) ?></option>
                                        <?php endforeach; ?>
                                        <option value="other"><?= htmlspecialchars(t('➕ Other (specify)…')) ?></option>
                                    </select>
                                    <div id="department_other_box" class="input-group mt-2 d-none">
                                        <input type="text" class="form-control" id="department_other" name="department_other" placeholder="<?= t('Type new department — it will be saved') ?>">
                                        <button type="button" class="btn btn-outline-secondary" id="department_other_back" title="<?= htmlspecialchars(t('Back to list')) ?>"><i class="bi bi-arrow-left"></i></button>
                                    </div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="designation_id" class="form-label"><?= htmlspecialchars(t('Designation')) ?> <span class="text-danger">*</span></label>
                                    <select class="form-select select2-static" id="designation_id" name="designation_id" required>
                                        <option value=""><?= htmlspecialchars(t('Select Designation')) ?></option>
                                        <?php foreach ($designations as $designation): ?>
                                        <option value="<?= $designation['designation_id'] ?>" data-department-id="<?= $designation['department_id'] ?>"><?= caseFormat($designation['designation_name']) ?></option>
                                        <?php endforeach; ?>
                                        <option value="other"><?= htmlspecialchars(t('➕ Other (specify)…')) ?></option>
                                    </select>
                                    <div id="designation_other_box" class="input-group mt-2 d-none">
                                        <input type="text" class="form-control" id="designation_other" name="designation_other" placeholder="<?= t('Type new designation — it will be saved') ?>">
                                        <button type="button" class="btn btn-outline-secondary" id="designation_other_back" title="<?= htmlspecialchars(t('Back to list')) ?>"><i class="bi bi-arrow-left"></i></button>
                                    </div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="employment_type_id" class="form-label"><?= htmlspecialchars(t('Employment Type')) ?> <span class="text-danger">*</span></label>
                                    <select class="form-select select2-static" id="employment_type_id" name="employment_type_id" required>
                                        <option value=""><?= htmlspecialchars(t('Select Type')) ?></option>
                                        <?php foreach ($employment_types as $type): ?>
                                        <option value="<?= $type['type_id'] ?>"><?= caseFormat($type['type_name']) ?></option>
                                        <?php endforeach; ?>
                                        <option value="other"><?= htmlspecialchars(t('➕ Other (specify)…')) ?></option>
                                    </select>
                                    <div id="employment_type_other_box" class="input-group mt-2 d-none">
                                        <input type="text" class="form-control" id="employment_type_other" name="employment_type_other" placeholder="<?= t('Type new employment type — it will be saved') ?>">
                                        <button type="button" class="btn btn-outline-secondary" id="employment_type_other_back" title="<?= htmlspecialchars(t('Back to list')) ?>"><i class="bi bi-arrow-left"></i></button>
                                    </div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="employment_status" class="form-label"><?= htmlspecialchars(t('Employment Status')) ?> <span class="text-danger">*</span></label>
                                    <select class="form-select select2-static" id="employment_status" name="employment_status" required>
                                        <option value="probation" selected><?= htmlspecialchars(t('Probation')) ?></option>
                                        <option value="active"><?= htmlspecialchars(t('Active')) ?></option>
                                        <option value="contract"><?= htmlspecialchars(t('Contract')) ?></option>
                                        <option value="on_leave"><?= htmlspecialchars(t('On Leave')) ?></option>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="probation_end_date" class="form-label"><?= t('Probation End Date') ?></label>
                                    <input type="date" class="form-control" id="probation_end_date" name="probation_end_date">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="contract_end_date" class="form-label"><?= t('Contract End Date') ?></label>
                                    <input type="date" class="form-control" id="contract_end_date" name="contract_end_date">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="reporting_to_id" class="form-label"><?= t('Reporting To') ?></label>
                                    <select class="form-select select2-employee-ajax" id="reporting_to_id" name="reporting_to_id" style="width:100%"></select>
                                    <div class="form-text" id="reporting_to_legacy_hint"></div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="work_location" class="form-label"><?= t('Work Location') ?></label>
                                    <input type="text" class="form-control" id="work_location" name="work_location" placeholder="<?= t('Office location') ?>">
                                </div>
                                <?php if (projectsModuleActive()): ?>
                                <div class="col-md-6 mb-3">
                                    <label for="project_id" class="form-label"><?= t('Assign to Project') ?></label>
                                    <select class="form-select select2-static" id="project_id" name="project_id">
                                        <option value=""><?= htmlspecialchars(t('No Project / General')) ?></option>
                                        <?php foreach ($projects as $project): ?>
                                        <option value="<?= $project['project_id'] ?>" <?= ($url_project_id == $project['project_id']) ? 'selected' : '' ?>>
                                            <?= caseFormat($project['project_name']) ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="text-muted"><?= htmlspecialchars(t('Optional: Link this employee to a specific project.')) ?></small>
                                </div>
                                <?php endif; ?>
                                <div class="col-md-<?= projectsModuleActive() ? 6 : 12 ?> mb-3">
                                    <label for="warehouse_id" class="form-label"><?= wLabel(t('Assign to Warehouse'), t('Assign to Shop')) ?></label>
                                    <!-- Plain <select>, NOT select2 — every other Project+Warehouse pair in
                                         BMS keeps Warehouse native so bindWarehouseToProject()'s show/hide +
                                         val('') can update it directly (Select2 needs an extra
                                         .trigger('change') to stay in sync, which this shared helper
                                         intentionally does not add — see assets/js/warehouse-project-filter.js). -->
                                    <select class="form-select" id="warehouse_id" name="warehouse_id">
                                        <option value=""><?= wLabel(t('No Warehouse'), t('No Shop')) ?></option>
                                        <?= renderWarehouseOptions($emp_warehouses) ?>
                                    </select>
                                    <small class="text-muted"><?= wLabel(
                                        t("Optional: the employee's physical work location. Shows warehouses for the selected project, or unassigned warehouses when no project is chosen."),
                                        t("Optional: the employee's physical work location. Shows shops for the selected project, or unassigned shops when no project is chosen.")
                                    ) ?></small>
                                </div>
                            </div>
                        </div>

                        <!-- Salary & Benefits Step -->
                        <div class="wizard-step" id="step-2" style="display:none;">
                            <div class="row">
                                <div class="col-md-4 mb-3">
                                    <label for="basic_salary" class="form-label"><?= htmlspecialchars(t('Basic Salary')) ?> <span class="text-danger">*</span></label>
                                    <input type="number" class="form-control" id="basic_salary" name="basic_salary" step="0.01" required placeholder="0.00">
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="hourly_rate" class="form-label"><?= t('Hourly Rate') ?></label>
                                    <input type="number" class="form-control" id="hourly_rate" name="hourly_rate" step="0.01" placeholder="<?= t('Hourly rate if applicable') ?>">
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="standard_working_hours" class="form-label"><?= t('Working Hours (per day)') ?></label>
                                    <input type="number" class="form-control" id="standard_working_hours" name="standard_working_hours" step="0.5" min="0" value="8" placeholder="8">
                                    <small class="text-muted"><?= htmlspecialchars(t('Attendance overtime is measured against this employee\'s own hours, not one company-wide number.')) ?></small>
                                </div>
                                <div class="col-md-4 mb-3">
                                    <label for="currency" class="form-label"><?= t('Currency') ?></label>
                                    <select class="form-select select2-static" id="currency" name="currency">
                                        <?php if (bmsIsDefaultCurrency()): /* TZS company: the list as before */ ?>
                                        <option value="TZS" selected><?= htmlspecialchars(t('Tanzanian Shilling (TZS)')) ?></option>
                                        <option value="USD"><?= htmlspecialchars(t('US Dollar (USD)')) ?></option>
                                        <option value="EUR"><?= htmlspecialchars(t('Euro (EUR)')) ?></option>
                                        <option value="GBP"><?= htmlspecialchars(t('British Pound (GBP)')) ?></option>
                                        <?php else: /* other currency: only the company's own (core/currency.php) */ ?>
                                        <?= bmsCompanyCurrencyOptionHtml() ?>
                                        <?php endif; ?>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="payment_frequency" class="form-label"><?= t('Payment Frequency') ?></label>
                                    <select class="form-select select2-static" id="payment_frequency" name="payment_frequency">
                                        <option value="monthly" selected><?= htmlspecialchars(t('Monthly')) ?></option>
                                        <option value="biweekly"><?= htmlspecialchars(t('Bi-Weekly')) ?></option>
                                        <option value="weekly"><?= htmlspecialchars(t('Weekly')) ?></option>
                                        <option value="daily"><?= htmlspecialchars(t('Daily')) ?></option>
                                        <option value="hourly"><?= htmlspecialchars(t('Hourly')) ?></option>
                                        <option value="other"><?= htmlspecialchars(t('➕ Other (specify)…')) ?></option>
                                    </select>
                                    <div id="payment_frequency_other_box" class="input-group mt-2 d-none">
                                        <input type="text" class="form-control" id="payment_frequency_other" name="payment_frequency_other" placeholder="<?= htmlspecialchars(t('e.g. 10 days, 3 months — it will be saved')) ?>">
                                        <button type="button" class="btn btn-outline-secondary" id="payment_frequency_other_back" title="<?= htmlspecialchars(t('Back to list')) ?>"><i class="bi bi-arrow-left"></i></button>
                                    </div>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="payment_method" class="form-label"><?= t('Payment Method') ?></label>
                                    <select class="form-select select2-static" id="payment_method" name="payment_method">
                                        <option value="bank"><?= htmlspecialchars(t('Bank Transfer')) ?></option>
                                        <option value="cash"><?= htmlspecialchars(t('Cash')) ?></option>
                                        <option value="check"><?= htmlspecialchars(t('Check')) ?></option>
                                        <option value="mobile"><?= htmlspecialchars(t('Mobile Money')) ?></option>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="tax_id" class="form-label"><?= t('Tax ID (TIN)') ?></label>
                                    <input type="text" class="form-control" id="tax_id" name="tax_id" placeholder="<?= t('Tax Identification Number') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="social_security_number" class="form-label"><?= t('Social Security Number') ?></label>
                                    <input type="text" class="form-control" id="social_security_number" name="social_security_number" placeholder="<?= t('SSN/NIDA') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label class="form-label"><?= t('Benefits') ?></label>
                                    <div class="row">
                                        <div class="col-md-3">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" id="health_insurance" name="benefits[]" value="health_insurance">
                                                <label class="form-check-label" for="health_insurance"><?= t('Health Insurance') ?></label>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" id="life_insurance" name="benefits[]" value="life_insurance">
                                                <label class="form-check-label" for="life_insurance"><?= t('Life Insurance') ?></label>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" id="pension" name="benefits[]" value="pension">
                                                <label class="form-check-label" for="pension"><?= t('Pension') ?></label>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" id="transport_allowance" name="benefits[]" value="transport_allowance">
                                                <label class="form-check-label" for="transport_allowance"><?= t('Transport Allowance') ?></label>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Contact Details Step -->
                        <div class="wizard-step" id="step-3" style="display:none;">
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="email" class="form-label"><?= htmlspecialchars(t('Email Address')) ?> <span class="text-danger">*</span></label>
                                    <input type="email" class="form-control" id="email" name="email" required placeholder="employee@company.com">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="phone" class="form-label"><?= htmlspecialchars(t('Phone Number')) ?> <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="phone" name="phone" required placeholder="+255 123 456 789">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="alternate_phone" class="form-label"><?= t('Alternate Phone') ?></label>
                                    <input type="text" class="form-control" id="alternate_phone" name="alternate_phone" placeholder="<?= t('Alternate phone number') ?>">
                                </div>


                                <div class="col-md-6 mb-3">
                                    <label for="physical_address" class="form-label"><?= htmlspecialchars(t('Physical Address')) ?> <span class="text-danger">*</span></label>
                                    <textarea class="form-control" id="physical_address" name="physical_address" rows="2" required placeholder="<?= htmlspecialchars(t('e.g. Msasani, Dar es Salaam')) ?>"></textarea>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="postal_address" class="form-label"><?= t('Postal Address') ?></label>
                                    <textarea class="form-control" id="postal_address" name="postal_address" rows="2" placeholder="<?= htmlspecialchars(t('e.g. P.O. Box 1234, Dar es Salaam')) ?>"></textarea>
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="country" class="form-label"><?= t('Country') ?></label>
                                    <input type="text" class="form-control" id="country" name="country" placeholder="<?= t('Country') ?>" value="Tanzania">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="state" class="form-label"><?= t('Region') ?></label>
                                    <input type="text" class="form-control" id="state" name="state" placeholder="<?= htmlspecialchars(t('e.g. Dar es Salaam')) ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="city" class="form-label"><?= t('District') ?></label>
                                    <input type="text" class="form-control" id="city" name="city" placeholder="<?= htmlspecialchars(t('e.g. Ilala')) ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="ward" class="form-label"><?= t('Ward') ?></label>
                                    <input type="text" class="form-control" id="ward" name="ward" placeholder="<?= htmlspecialchars(t('e.g. Kariakoo')) ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="village" class="form-label"><?= t('Street/Village') ?></label>
                                    <input type="text" class="form-control" id="village" name="village" placeholder="<?= htmlspecialchars(t('e.g. Mtaa wa Kariakoo')) ?>">
                                </div>

                                <!-- Emergency Contact Sub-section -->
                                <div class="col-12 mb-2 mt-3">
                                    <div class="d-flex align-items-center gap-2">
                                        <i class="bi bi-person-exclamation text-primary"></i>
                                        <h6 class="fw-bold text-primary mb-0" style="font-size: 0.9rem; letter-spacing: 0.5px; text-transform: uppercase;"><?= t('Emergency Contact') ?></h6>
                                    </div>
                                    <hr class="mt-1 mb-2 border-primary border-opacity-25">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="emergency_contact" class="form-label"><?= htmlspecialchars(t('Contact Name')) ?> <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="emergency_contact" name="emergency_contact" required placeholder="<?= t('Full name of emergency contact') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="emergency_contact_relationship" class="form-label"><?= t('Relationship with Employee') ?></label>
                                    <input type="text" class="form-control" id="emergency_contact_relationship" name="emergency_contact_relationship" placeholder="<?= htmlspecialchars(t('e.g. Spouse, Parent, Sibling')) ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="emergency_contact_phone" class="form-label"><?= htmlspecialchars(t('Phone Number')) ?> <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="emergency_contact_phone" name="emergency_contact_phone" required placeholder="<?= t('Phone number of emergency contact') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="emergency_contact_email" class="form-label"><?= htmlspecialchars(t('Email Address')) ?> <small class="text-muted"><?= htmlspecialchars(t('(if available)')) ?></small></label>
                                    <input type="email" class="form-control" id="emergency_contact_email" name="emergency_contact_email" placeholder="contact@example.com">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="emergency_contact_postal_address" class="form-label"><?= htmlspecialchars(t('Postal Address')) ?> <small class="text-muted"><?= htmlspecialchars(t('(of Contact)')) ?></small></label>
                                    <input type="text" class="form-control" id="emergency_contact_postal_address" name="emergency_contact_postal_address" placeholder="<?= t('P.O. Box or postal address') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="emergency_contact_physical_address" class="form-label"><?= htmlspecialchars(t('Physical Address')) ?> <small class="text-muted"><?= htmlspecialchars(t('(of Contact)')) ?></small></label>
                                    <textarea class="form-control" id="emergency_contact_physical_address" name="emergency_contact_physical_address" rows="2" placeholder="<?= t('Street, neighbourhood, town/city') ?>"></textarea>
                                </div>
                            </div>
                        </div>
                        
                        <!-- Bank & Documents Step -->
                        <div class="wizard-step" id="step-4" style="display:none;">
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="bank_name" class="form-label"><?= t('Bank Name') ?></label>
                                    <input type="text" class="form-control" id="bank_name" name="bank_name" placeholder="<?= t('Bank name') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="account_holder_name" class="form-label"><?= t('Account Holder Name') ?></label>
                                    <input type="text" class="form-control" id="account_holder_name" name="account_holder_name" placeholder="<?= t('Name on the bank account') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="bank_account" class="form-label"><?= t('Bank Account Number') ?></label>
                                    <input type="text" class="form-control" id="bank_account" name="bank_account" placeholder="<?= t('Bank account number') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="bank_swift_code" class="form-label"><?= htmlspecialchars(t('Bank Identifier Code')) ?> <small class="text-muted"><?= t('(SWIFT/routing)') ?></small></label>
                                    <input type="text" class="form-control" id="bank_swift_code" name="bank_swift_code" placeholder="<?= htmlspecialchars(t('e.g. CORUTZTZ')) ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="bank_branch" class="form-label"><?= t('Bank Branch') ?></label>
                                    <input type="text" class="form-control" id="bank_branch" name="bank_branch" placeholder="<?= t('Bank branch') ?>">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label for="mobile_money" class="form-label"><?= t('Mobile Money Number') ?></label>
                                    <input type="text" class="form-control" id="mobile_money" name="mobile_money" placeholder="<?= t('Mobile money number') ?>">
                                </div>
                                <div class="col-12 mb-3">
                                    <label class="form-label"><?= t('Required Documents') ?></label>
                                    <div class="row g-3">
                                        <!-- Compulsory Documents -->
                                        <div class="col-md-4">
                                            <div class="mb-2">
                                                <label class="form-label fw-bold"><?= htmlspecialchars(t('CV/Resume')) ?> <span class="text-danger">*</span></label>
                                                <input type="file" class="form-control form-control-sm" id="cv_file" name="cv_file" accept=".pdf,.doc,.docx" required>
                                                <div class="invalid-feedback"><?= htmlspecialchars(t('CV/Resume is compulsory')) ?></div>
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="mb-2">
                                                <label class="form-label fw-bold"><?= htmlspecialchars(t('ID Copy')) ?> <span class="text-danger">*</span></label>
                                                <input type="file" class="form-control form-control-sm" id="id_file" name="id_file" accept=".pdf,.jpg,.jpeg,.png" required>
                                                <div class="invalid-feedback"><?= htmlspecialchars(t('ID Copy is compulsory')) ?></div>
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="mb-2">
                                                <label class="form-label fw-bold"><?= htmlspecialchars(t('Certificates')) ?> <span class="text-danger">*</span></label>
                                                <input type="file" class="form-control form-control-sm" id="certificates_file" name="certificates_file" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png" required>
                                                <div class="invalid-feedback"><?= htmlspecialchars(t('Certificates are compulsory')) ?></div>
                                            </div>
                                        </div>

                                        <div class="col-12"><hr class="my-1"></div>
                                        <div class="col-12">
                                            <label class="form-label small text-muted"><?= t('Additional / Optional Documents (Tick to upload)') ?></label>
                                        </div>
                                        
                                        <!-- Optional Documents -->
                                        <div class="col-md-4">
                                            <div class="form-check mb-2">
                                                <input class="form-check-input" type="checkbox" id="intro_letter_attached" name="documents[]" value="intro_letter" onchange="toggleDocUpload('intro_letter')">
                                                <label class="form-check-label" for="intro_letter_attached"><?= t('Introduction Letter') ?></label>
                                            </div>
                                            <div id="intro_letter_upload_div" class="d-none">
                                                <input type="file" class="form-control form-control-sm" id="intro_letter_file" name="intro_letter_file" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx">
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="form-check mb-2">
                                                <input class="form-check-input" type="checkbox" id="app_letter_attached" name="documents[]" value="app_letter" onchange="toggleDocUpload('app_letter')">
                                                <label class="form-check-label" for="app_letter_attached"><?= t('Application Letter') ?></label>
                                            </div>
                                            <div id="app_letter_upload_div" class="d-none">
                                                <input type="file" class="form-control form-control-sm" id="app_letter_file" name="app_letter_file" accept=".pdf,.doc,.docx">
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="form-check mb-2">
                                                <input class="form-check-input" type="checkbox" id="other_doc_attached" onchange="toggleOtherDocs()">
                                                <label class="form-check-label" for="other_doc_attached"><?= t('Others') ?></label>
                                            </div>
                                        </div>

                                        <!-- Others: repeatable name + file rows -->
                                        <div class="col-12 d-none" id="other_doc_upload_div">
                                            <div class="card border-primary">
                                                <div class="card-body p-3">
                                                    <div class="small text-muted mb-2">
                                                        <i class="bi bi-info-circle text-primary me-1"></i>
                                                        <?= htmlspecialchars(t('Name each document so it can be identified later. Add as many as you need.')) ?>
                                                    </div>

                                                    <!-- Documents already on file (edit mode) -->
                                                    <div id="existing_extra_docs" class="mb-2"></div>

                                                    <!-- New rows -->
                                                    <div id="extra_docs_rows"></div>

                                                    <button type="button" class="btn btn-sm btn-outline-primary mt-1" id="add_extra_doc_btn" onclick="addExtraDocRow()">
                                                        <i class="bi bi-plus-circle me-1"></i> <?= htmlspecialchars(t('Add another document')) ?>
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-12 mb-3">
                                    <label for="additional_notes" class="form-label"><?= t('Additional Notes') ?></label>
                                    <textarea class="form-control" id="additional_notes" name="additional_notes" rows="3" placeholder="<?= t('Any additional notes or information') ?>"></textarea>
                                </div>
                            </div>
                        </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer" style="position: relative; z-index: 2000; pointer-events: auto !important;">
                    <button type="button" class="btn btn-secondary me-auto" id="prevBtn" style="display:none;" onclick="console.log('Prev'); window.nextTab(-1);">
                        <i class="bi bi-arrow-left"></i> <?= htmlspecialchars(t('Previous')) ?>
                    </button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= htmlspecialchars(t('Cancel')) ?></button>
                    <button type="button" class="btn btn-primary" id="nextBtn" onclick="console.log('Next'); window.nextTab(1);">
                        <?= htmlspecialchars(t('Next')) ?> <i class="bi bi-arrow-right"></i>
                    </button>
                    <button type="button" class="btn btn-success" id="saveBtn" style="display:none;" onclick="window.submitEmployeeForm();">
                        <i class="bi bi-check-circle"></i> <?= htmlspecialchars(t('Save Employee')) ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Import Employees Modal -->
<div class="modal fade" id="importEmployeesModal" tabindex="-1" aria-labelledby="importEmployeesModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-info text-white">
                <h5 class="modal-title" id="importEmployeesModalLabel">
                    <i class="bi bi-upload"></i> <?= htmlspecialchars(t('Import Employees')) ?>
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <form id="importEmployeesForm" enctype="multipart/form-data">
                <div class="modal-body">
                    <div id="import-message" class="mb-3"></div>
                    
                    <div class="alert alert-info">
                        <h6><i class="bi bi-info-circle"></i> <?= htmlspecialchars(t('Import Instructions:')) ?></h6>
                        <ul class="mb-0">
                            <li><?= htmlspecialchars(t('Download the template file first')) ?></li>
                            <li><?= htmlspecialchars(t('Fill in the employee data')) ?></li>
                            <li><?= htmlspecialchars(t('Upload the completed file')) ?></li>
                            <li><?= htmlspecialchars(t('File must be in CSV format')) ?></li>
                            <li><?= htmlspecialchars(t('Maximum file size: 5MB')) ?></li>
                        </ul>
                    </div>
                    
                    <div class="mb-3">
                        <label for="import_file" class="form-label"><?= htmlspecialchars(t('Select CSV File')) ?> <span class="text-danger">*</span></label>
                        <input type="file" class="form-control" id="import_file" name="import_file" accept=".csv" required>
                    </div>
                    
                    <div class="mb-3">
                        <label for="import_action" class="form-label"><?= t('Import Action') ?></label>
                        <select class="form-select" id="import_action" name="import_action">
                            <option value="add_new"><?= htmlspecialchars(t('Add New Employees Only')) ?></option>
                            <option value="update_existing"><?= htmlspecialchars(t('Update Existing Employees')) ?></option>
                            <option value="add_update"><?= htmlspecialchars(t('Add New & Update Existing')) ?></option>
                        </select>
                    </div>
                    
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="skip_errors" name="skip_errors">
                        <label class="form-check-label" for="skip_errors">
                            <?= htmlspecialchars(t('Skip rows with errors and continue')) ?>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" onclick="downloadTemplate()">
                        <i class="bi bi-download"></i> <?= htmlspecialchars(t('Download Template')) ?>
                    </button>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= htmlspecialchars(t('Cancel')) ?></button>
                    <button type="submit" class="btn btn-info">
                        <i class="bi bi-upload"></i> <?= htmlspecialchars(t('Import Employees')) ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php endif; ?>

<!-- Include DataTables and other scripts -->
<!-- <script src="https://code.jquery.com/jquery-3.6.0.min.js"></script> -->
<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.html5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.1/js/buttons.print.min.js"></script>

<script src="<?= getUrl('assets/js/location_cascade.js') ?>"></script>
<script src="<?= getUrl('assets/js/warehouse-project-filter.js') ?>"></script>
<script>
// Location cascade engine — Tanzania gets defined dropdowns (Region→District→
// Ward→Street/Village), other countries fall back to free text automatically.
// The Add modal's form doubles as the full-edit form, so ONE cascade serves both.
let employeeLocationCascade;

// Project -> Warehouse cascade (assets/js/warehouse-project-filter.js) — same
// shared helper Procurement/Sales use. The Add/Edit modal is one shared form,
// so this binds once here rather than per-open; edit-load calls
// empWarehouseFilter.refresh() after setting both fields (see loadEmployeeData).
let empWarehouseFilter;

// Initialize Select2 on elements with select2-static class
function initEmpSelect2(context, dropdownParent) {
    var opts = { theme: 'bootstrap-5', width: '100%', allowClear: true };
    if (dropdownParent) opts.dropdownParent = dropdownParent;
    $(context).find('.select2-static').each(function() {
        var $el = $(this);
        if ($el.hasClass('select2-hidden-accessible')) {
            $el.select2('destroy');
        }
        var placeholder = $el.find('option[value=""]').first().text() || <?= tj('Select...') ?>;
        $el.select2($.extend({}, opts, { placeholder: placeholder }));
    });
}

// Live preview for the profile photo picked in the wizard's Personal Info step.
function resetEmpPhotoPreview() {
    $('#photo_file').val('');
    $('#photo_preview_img').addClass('d-none').attr('src', '');
    $('#photo_preview_icon').removeClass('d-none');
}
$(document).on('change', '#photo_file', function() {
    const file = this.files && this.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = function(e) {
        $('#photo_preview_img').attr('src', e.target.result).removeClass('d-none');
        $('#photo_preview_icon').addClass('d-none');
    };
    reader.readAsDataURL(file);
});

// --- Department → Designation cascade + "Other (specify)" (Step 2) ---------
// Master list of designations (id, name, department_id) so the Designation
// dropdown can be narrowed to the chosen Department without a round-trip.
window.EMP_DESIGNATIONS = <?= json_encode(array_map(function ($d) {
    return [
        'id'   => (int)$d['designation_id'],
        'name' => $d['designation_name'],
        'dept' => $d['department_id'] !== null ? (int)$d['department_id'] : null,
    ];
}, $designations), JSON_UNESCAPED_UNICODE) ?>;

// Rebuild the Designation <select> to only those under $departmentId, keeping
// the current selection if it still belongs. Re-inits Select2 on the modal.
function rebuildDesignationOptions(departmentId, keepValue) {
    var $sel = $('#designation_id');
    var current = (keepValue !== undefined) ? String(keepValue) : String($sel.val() || '');
    var isOther = String(departmentId) === 'other';
    var deptNum = parseInt(departmentId, 10);

    var html = '<option value=""><?= htmlspecialchars(t('Select Designation')) ?></option>';
    var currentStillValid = false;
    if (!isOther && !isNaN(deptNum)) {
        window.EMP_DESIGNATIONS.forEach(function (d) {
            if (d.dept === deptNum) {
                var sel = (String(d.id) === current) ? ' selected' : '';
                if (sel) currentStillValid = true;
                html += '<option value="' + d.id + '" data-department-id="' + d.dept + '"' + sel + '>' +
                        $('<div>').text(d.name).html() + '</option>';
            }
        });
    }
    html += '<option value="other"><?= htmlspecialchars(t('➕ Other (specify)…')) ?></option>';
    if (current === 'other') { html = html.replace('value="other">', 'value="other" selected>'); }

    if ($sel.hasClass('select2-hidden-accessible')) { $sel.select2('destroy'); }
    $sel.html(html);
    if (!currentStillValid && current !== 'other') { $sel.val(''); }

    var $modal = $sel.closest('.modal');
    $sel.select2({ theme: 'bootstrap-5', width: '100%', allowClear: true,
                   placeholder: <?= tj('Select Designation') ?>, dropdownParent: $modal.length ? $modal : undefined });
    // If Department is "Other" (brand-new), there are no designations to pick —
    // drop straight into the Designation "Other" text box.
    toggleEmpOther('designation_id', 'designation_other_box', 'designation_other', $sel.val() === 'other');
}

// Swap a Select2 dropdown for its free-text "Other" input (and back).
function toggleEmpOther(selectId, boxId, inputId, isOther) {
    var $sel = $('#' + selectId), $box = $('#' + boxId), $input = $('#' + inputId);
    if (isOther) {
        $sel.addClass('d-none').next('.select2-container').addClass('d-none');
        $box.removeClass('d-none');
        $input.attr('required', true).trigger('focus');
    } else {
        $sel.removeClass('d-none').next('.select2-container').removeClass('d-none');
        $box.addClass('d-none');
        $input.attr('required', false).val('').removeClass('is-invalid');
    }
}

// "Reporting To" is scoped to the chosen Department: if that department has a
// LEADER set, only the leader (+ assistant) can be picked; if it has NO leader,
// every employee in that department is offered. Submits reporting_to_id; the
// server dual-writes the legacy reporting_to varchar from the chosen name.
// (Replaces the old free-across-all-employees AJAX picker.)
// Renders each Reporting-To option/selection as "Name  [Leader]" with a coloured
// role badge, so it's always obvious who is the Leader vs the Assistant Leader.
function fmtReportingOption(state) {
    if (!state.id) return state.text;
    const role = state.element ? $(state.element).attr('data-role') : '';
    const $span = $('<span>').text($(state.element).attr('data-name') || state.text);
    if (role) {
        const bg = role === 'Leader' ? '#0d6efd' : '#6f42c1';
        $span.append($('<span>').text(role).css({
            background: bg, color: '#fff', borderRadius: '4px',
            padding: '1px 6px', marginLeft: '6px', fontSize: '0.72rem'
        }));
    }
    return $span;
}

function loadReportingToOptions(departmentId, selectedId, selectedName, dropdownParent) {
    const $el = $('#reporting_to_id');
    if ($el.hasClass('select2-hidden-accessible')) $el.select2('destroy');
    $el.empty().append(new Option('', '', false, false));
    $('#reporting_to_legacy_hint').text('');

    const initSelect2 = (placeholder) => $el.select2({
        theme: 'bootstrap-5', width: '100%', allowClear: true,
        placeholder: placeholder, dropdownParent: dropdownParent || undefined,
        templateResult: fmtReportingOption, templateSelection: fmtReportingOption,
        escapeMarkup: m => m
    });

    // 'other' (brand-new department) or none → nothing to report to yet.
    if (!departmentId || departmentId === 'other') {
        initSelect2('Select a department first');
        return;
    }

    const editingId = $('#employee_id').val() || '';
    $.getJSON(APP_URL + '/api/get_reporting_to_options',
        { department_id: departmentId, exclude_id: editingId, _ts: Date.now() }, function (res) {
        const results = (res && res.results) || [];
        results.forEach(o => {
            const opt = new Option(o.text, o.id, false, false);
            opt.setAttribute('data-name', o.name || o.text);
            if (o.role) opt.setAttribute('data-role', o.role);
            $el.append(opt);
        });
        // Keep an already-set manager selectable even if outside the current list.
        if (selectedId && !results.some(o => String(o.id) === String(selectedId))) {
            const opt = new Option(selectedName || ('#' + selectedId), selectedId, false, false);
            opt.setAttribute('data-name', selectedName || ('#' + selectedId));
            $el.append(opt);
        }
        const mode = res && res.mode;
        initSelect2(mode === 'leadership' ? 'Select leader / assistant…' : <?= tj('Select employee…') ?>);
        if (selectedId) { $el.val(String(selectedId)).trigger('change.select2'); }
        if (mode === 'leadership') $('#reporting_to_legacy_hint').html('<i class="bi bi-info-circle"></i> <?= htmlspecialchars(t('This department has leadership set — pick the')) ?> <strong><?= htmlspecialchars(t('Leader')) ?></strong> <?= htmlspecialchars(t('or')) ?> <strong><?= htmlspecialchars(t('Assistant Leader')) ?></strong>.');
        else if (mode === 'all') $('#reporting_to_legacy_hint').text(<?= tj('No leader set for this department — pick any employee in it.') ?>);
    });
}

// Edit mode: remember who this employee reports to; the modal's shown handler
// loads the department-scoped options and re-selects this person.
function populateReportingTo(emp) {
    window._editReportingToId = emp.reporting_to_id || '';
    window._editReportingToName = emp.reporting_to || '';
}

$(document).ready(function() {
    // Filter selects (outside any modal)
    $('.select2-static:not(.modal .select2-static)').each(function() {
        var $el = $(this);
        if ($el.hasClass('select2-hidden-accessible')) return;
        var placeholder = $el.find('option[value=""]').first().text() || <?= tj('Select...') ?>;
        $el.select2({ theme: 'bootstrap-5', width: '100%', allowClear: true, placeholder: placeholder });
    });

    empWarehouseFilter = bindWarehouseToProject({
        onFiltered: function (cleared) {
            if (cleared) { /* selected warehouse no longer valid for the new project — left blank */ }
        }
    });

    // Designation filter narrows to whatever Department filter is selected.
    $('#departmentFilter').on('change', rebuildDesignationFilterOptions);

    // Modal selects — initialize when modal opens
    $('#addEmployeeModal').on('shown.bs.modal', function() {
        initEmpSelect2($(this), $(this));
        // Narrow designations to the (pre)selected department without clobbering
        // an already-chosen designation (edit mode populates before this fires).
        // With no department yet (fresh add) the list is empty until one is picked.
        var deptVal = $('#department_id').val() || '';
        rebuildDesignationOptions(deptVal, $('#designation_id').val());
        toggleEmpOther('department_id', 'department_other_box', 'department_other', deptVal === 'other');
        toggleEmpOther('employment_type_id', 'employment_type_other_box', 'employment_type_other', $('#employment_type_id').val() === 'other');
        toggleEmpOther('payment_frequency', 'payment_frequency_other_box', 'payment_frequency_other', $('#payment_frequency').val() === 'other');
        // Reporting To — department-scoped (leader/assistant, else dept employees).
        loadReportingToOptions(deptVal, window._editReportingToId || '', window._editReportingToName || '', $(this));
        window._editReportingToId = ''; window._editReportingToName = '';
    });
    // Department → Designation cascade + "Other (specify)" wiring (delegated so
    // it survives the Designation select being rebuilt/re-init'd by Select2).
    $(document).on('change', '#department_id', function() {
        var val = $(this).val();
        toggleEmpOther('department_id', 'department_other_box', 'department_other', val === 'other');
        // New department picked → reset designation to that department's list.
        rebuildDesignationOptions(val, '');
        // …and refresh Reporting To to that department's leadership / employees.
        loadReportingToOptions(val, '', '', $('#addEmployeeModal'));
    });
    $(document).on('change', '#designation_id', function() {
        toggleEmpOther('designation_id', 'designation_other_box', 'designation_other', $(this).val() === 'other');
    });
    $(document).on('click', '#department_other_back', function() {
        toggleEmpOther('department_id', 'department_other_box', 'department_other', false);
        $('#department_id').val('').trigger('change');
    });
    $(document).on('click', '#designation_other_back', function() {
        var $sel = $('#designation_id');
        $sel.val('');
        if ($sel.hasClass('select2-hidden-accessible')) { $sel.trigger('change.select2'); }
        toggleEmpOther('designation_id', 'designation_other_box', 'designation_other', false);
    });
    // Employment Type "Other (specify)" — same self-growing mechanism (no cascade).
    $(document).on('change', '#employment_type_id', function() {
        toggleEmpOther('employment_type_id', 'employment_type_other_box', 'employment_type_other', $(this).val() === 'other');
    });
    $(document).on('click', '#employment_type_other_back', function() {
        var $sel = $('#employment_type_id');
        $sel.val('');
        if ($sel.hasClass('select2-hidden-accessible')) { $sel.trigger('change.select2'); }
        toggleEmpOther('employment_type_id', 'employment_type_other_box', 'employment_type_other', false);
    });
    // Payment Frequency "Other (specify)" — same swap-in-place mechanism.
    $(document).on('change', '#payment_frequency', function() {
        toggleEmpOther('payment_frequency', 'payment_frequency_other_box', 'payment_frequency_other', $(this).val() === 'other');
    });
    $(document).on('click', '#payment_frequency_other_back', function() {
        var $sel = $('#payment_frequency');
        $sel.val('monthly');
        if ($sel.hasClass('select2-hidden-accessible')) { $sel.trigger('change.select2'); }
        toggleEmpOther('payment_frequency', 'payment_frequency_other_box', 'payment_frequency_other', false);
    });

    // Initialize DataTable with server-side processing
    window.employeesTable = $('#employeesTable').DataTable({
        processing: true,
        serverSide: true,
        ajax: {
            url: APP_URL + '/api/get_employees',
            type: 'GET',
            data: function(d) { return Object.assign(d, EMP_LINK_FILTER); },
            error: function(xhr, error, thrown) {
                console.error('DataTables AJAX error:', error, thrown);
                console.log('Response:', xhr.responseText);
            }
        },
        columns: [
            BMSSerial.column({ title: <?= tj('S/NO') ?> }),
            { data: 0, title: <?= tj('Employee #') ?> },
            { data: 1, title: <?= tj('Name') ?> },
            { data: 2, title: <?= tj('Department') ?> },
            { data: 3, title: <?= tj('Designation') ?> },
            { data: 4, title: <?= tj('Project') ?> },
            { data: 5, title: <?= tj('Status') ?> },
            { data: 6, title: <?= tj('Attendance') ?> },
            { data: 7, title: <?= tj('Leaves') ?> },
            { data: 8, title: <?= tj('Payrolls') ?> },
            { data: 9, title: <?= tj('Joined') ?> },
            { data: 10, title: <?= tj('Actions') ?>, orderable: false, className: 'text-end' }
        ],
        language: {
            search: <?= tj('Search employees:') ?>,
            lengthMenu: <?= tj('Show _MENU_ employees per page') ?>,
            info: <?= tj('Showing _START_ to _END_ of _TOTAL_ employees') ?>,
            infoEmpty: <?= tj('No employees found') ?>,
            infoFiltered: <?= tj('(filtered from _MAX_ total employees)') ?>,
            loadingRecords: <?= tj('Loading employees...') ?>,
            processing: '<div class="spinner-border text-primary" role="status"><span class="visually-hidden"><?= htmlspecialchars(t('Loading...')) ?></span></div>',
            zeroRecords: <?= tj('No matching employees found') ?>,
            paginate: {
                first: <?= tj('First') ?>,
                last: <?= tj('Last') ?>,
                next: <?= tj('Next') ?>,
                previous: <?= tj('Previous') ?>
            }
        },
        responsive: true,
        dom: '<"d-none"B>rtip',
        buttons: [
            {
                extend: 'excelHtml5',
                className: 'buttons-excel', // Class to target for trigger
                title: 'Employees_List_' + new Date().toISOString().slice(0,10),
                exportOptions: {
                    columns: [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10]
                }
            }
        ],
        pageLength: 25,   // start with what the page's "Show" select says
        lengthChange: false, // Using custom selector
        order: [[2, 'asc']],
        autoWidth: false,
        columnDefs: [
            { orderable: false, targets: [11] } // Disable sorting on Actions column
        ]
    });

    // Add employee form submission
    $('#addEmployeeForm').on('submit', function(e) {
        e.preventDefault();
        
        const formData = $(this).serialize();
        const submitBtn = $(this).find('[type="submit"]');
        const selectedProjectId = $('#project_id').val();   // capture before any reset

        submitBtn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> '+<?= tj('Saving...') ?>+'');

        $.ajax({
            url: APP_URL + '/api/add_employee',
            type: 'POST',
            data: formData,
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    Swal.fire({
                        icon: 'success',
                        title: <?= tj('Success!') ?>,
                        text: response.message,
                        confirmButtonText: <?= tj('OK') ?>,
                        confirmButtonColor: '#28a745'
                    }).then(() => {
                        redirectAfterEmployeeSave(selectedProjectId);
                    });
                } else {
                    $('#add-employee-message').html('<div class="alert alert-danger">' + response.message + '</div>');
                    submitBtn.prop('disabled', false).html('<i class="bi bi-check-circle"></i> '+<?= tj('Save Employee') ?>+'');
                }
            },
            error: function(xhr, status, error) {
                $('#add-employee-message').html('<div class="alert alert-danger"><?= htmlspecialchars(t('An error occurred. Please try again.')) ?></div>');
                submitBtn.prop('disabled', false).html('<i class="bi bi-check-circle"></i> '+<?= tj('Save Employee') ?>+'');
                console.error('Error:', error);
            }
        });
    });

    // Import form submission
    $('#importEmployeesForm').on('submit', function(e) {
        e.preventDefault();
        
        const formData = new FormData(this);
        const submitBtn = $(this).find('[type="submit"]');
        
        submitBtn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> '+<?= tj('Importing...') ?>+'');

        $.ajax({
            url: APP_URL + '/api/import_employees',
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    $('#import-message').html('<div class="alert alert-success">' + response.message + '</div>');
                    if (response.results) {
                        let resultsHtml = '<div class="mt-2 text-start"><small>';
                        resultsHtml += <?= tj('Total rows:') ?> + ' ' + response.results.total_rows + '<br>';
                        resultsHtml += 'Successful: ' + response.results.successful + '<br>';
                        resultsHtml += 'Failed: ' + response.results.failed + '<br>';
                        resultsHtml += 'Skipped: ' + response.results.skipped + '<br>';
                        if (response.results.errors && response.results.errors.length > 0) {
                            resultsHtml += '<strong><?= htmlspecialchars(t('Errors:')) ?></strong><ul>';
                            response.results.errors.forEach(function(error) {
                                resultsHtml += '<li>' + error + '</li>';
                            });
                            resultsHtml += '</ul>';
                        }
                        resultsHtml += '</small></div>';
                        $('#import-message').append(resultsHtml);
                    }
                    
                    Swal.fire({
                        icon: 'success',
                        title: <?= tj('Success!') ?>,
                        text: response.message,
                        confirmButtonText: <?= tj('OK') ?>,
                        confirmButtonColor: '#28a745'
                    }).then(() => {
                        location.reload();
                    });
                } else {
                    Swal.fire(<?= tj('Error') ?>, response.message || <?= tj('Import failed.') ?>, 'error');
                    submitBtn.prop('disabled', false).html('<i class="bi bi-upload"></i> '+<?= tj('Import Employees') ?>+'');
                }
            },
            error: function(xhr, status, error) {
                console.error('Error:', error);
                Swal.fire(<?= tj('Error') ?>, <?= tj('An error occurred during import.') ?>, 'error');
                submitBtn.prop('disabled', false).html('<i class="bi bi-upload"></i> '+<?= tj('Import Employees') ?>+'');
            }
        });
    });

    // Location cascade (OOP location engine): defined dropdowns for Tanzania,
    // free-text automatically for countries without imported subdivisions.
    employeeLocationCascade = initLocationCascade({
        endpoint: '<?= buildUrl('api/location/options.php') ?>',
        fields: { country: '#country', region: '#state', district: '#city', ward: '#ward', village: '#village' },
        dropdownParent: '#addEmployeeModal'
    });

    // Reset forms when modals are closed
    $('#addEmployeeModal').on('hidden.bs.modal', function() {
        $('#addEmployeeForm')[0].reset();
        $('#add-employee-message').html('');
        employeeLocationCascade.setValues({ country: <?= tj('Tanzania') ?> }); // back to defaults
        // Native form reset() clears #warehouse_id's value but fires no 'change'
        // event, so the option list itself could still be filtered from whatever
        // project the last edit session had. Re-apply so a fresh Add always shows
        // the correct default (unassigned warehouses only).
        if (empWarehouseFilter) empWarehouseFilter.refresh();
        $('#addEmployeeForm [type="submit"]').prop('disabled', false).html('<i class="bi bi-check-circle"></i> '+<?= tj('Save Employee') ?>+'');
        toggleEmpOther('payment_frequency', 'payment_frequency_other_box', 'payment_frequency_other', false);
        $('#employeeTabs .nav-link:first').tab('show');
        if ($('#reporting_to_id').hasClass('select2-hidden-accessible')) {
            $('#reporting_to_id').empty().val(null).trigger('change');
        }
        $('#reporting_to_legacy_hint').text('');
    });
    
    $('#importEmployeesModal').on('hidden.bs.modal', function() {
        $('#importEmployeesForm')[0].reset();
        $('#import-message').html('');
        $('#importEmployeesForm [type="submit"]').prop('disabled', false).html('<i class="bi bi-upload"></i> '+<?= tj('Import Employees') ?>+'');
    });
    
});
</script>

<script>
// Wizard Functions - Exposed to Global Scope for robustness
window.currentStep = 0;
window.totalSteps = 5;
window.stepTitles = [
    "Personal Info", 
    "Employment", 
    "Salary & Benefits", 
    "Contact Details", 
    "Bank & Documents"
];

// Log when Add Employee modal is opened
$('#addEmployeeModal').on('show.bs.modal', function() {
    $.post(APP_URL + '/api/log_audit', {
        action: 'open_add_modal',
        activity_type: 'view',
        entity_type: 'employee',
        description: 'Opened Add New Employee modal'
    });
});

// Log when Import modal is opened
$('#importEmployeesModal').on('show.bs.modal', function() {
    $.post(APP_URL + '/api/log_audit', {
        action: 'open_import_modal',
        activity_type: 'view',
        entity_type: 'employee',
        description: 'Opened Import Employees modal'
    });
});

// Payment Frequency "Other (specify)" now uses the same swap-in-place mechanism
// as Department/Designation/Employment Type (toggleEmpOther) — the dropdown is
// replaced by the text input with a back arrow, not a separate box below.

window.toggleDocUpload = function(docType) {
    const mapping = {
        'intro_letter': '#intro_letter_attached',
        'app_letter': '#app_letter_attached'
    };

    const isChecked = $(mapping[docType]).is(':checked');
    const uploadDiv = $('#' + docType + '_upload_div');
    const fileInput = $('#' + docType + '_file');

    if (isChecked) {
        uploadDiv.removeClass('d-none');
        fileInput.attr('required', true);
    } else {
        uploadDiv.addClass('d-none');
        fileInput.attr('required', false).val('').removeClass('is-invalid');
    }
};

// ── Additional / Optional Documents ("Others") ───────────────────────────────
// Repeatable name + file pairs. Posted as extra_doc_name[] / extra_doc_file[];
// removals of already-saved rows are posted as removed_extra_doc_ids[].
window.extraDocRowSeq = 0;

window.toggleOtherDocs = function() {
    const on = $('#other_doc_attached').is(':checked');
    $('#other_doc_upload_div').toggleClass('d-none', !on);

    if (on) {
        // Give the user something to type into straight away.
        if ($('#extra_docs_rows').children().length === 0 && $('#existing_extra_docs').children().length === 0) {
            addExtraDocRow();
        }
    } else {
        // Unticking discards only the NEW rows — already-saved documents stay,
        // and are removed explicitly via their own Remove button.
        $('#extra_docs_rows').empty();
    }
};

window.addExtraDocRow = function() {
    const i = window.extraDocRowSeq++;
    const row = `
        <div class="row g-2 align-items-start mb-2 extra-doc-row" id="extra_doc_row_${i}">
            <div class="col-md-5">
                <input type="text" class="form-control form-control-sm" name="extra_doc_name[]"
                       placeholder="<?= t('Document name (e.g. Guarantee Letter)') ?>" aria-label="<?= htmlspecialchars(t('Document name')) ?>">
            </div>
            <div class="col-md-6">
                <input type="file" class="form-control form-control-sm" name="extra_doc_file[]"
                       accept=".pdf,.doc,.docx,.xls,.xlsx,.jpg,.jpeg,.png,.gif" aria-label="<?= htmlspecialchars(t('Document file')) ?>">
            </div>
            <div class="col-md-1 d-grid">
                <button type="button" class="btn btn-sm btn-outline-danger" title="<?= htmlspecialchars(t('Remove this row')) ?>"
                        onclick="removeExtraDocRow(${i})"><i class="bi bi-trash"></i></button>
            </div>
        </div>`;
    $('#extra_docs_rows').append(row);
};

window.removeExtraDocRow = function(i) {
    $('#extra_doc_row_' + i).remove();
};

// Edit mode — render documents already on file, each with a Remove button that
// queues a soft-delete rather than deleting immediately. Names come from user
// input, so they are inserted as text, never interpolated into markup.
window.renderExistingExtraDocs = function(docs) {
    const box = $('#existing_extra_docs').empty();
    if (!docs || !docs.length) return;

    box.append('<div class="small fw-bold mb-1"><?= htmlspecialchars(t('Documents on file')) ?></div>');

    docs.forEach(d => {
        const $row = $('<div>')
            .addClass('d-flex align-items-center justify-content-between border rounded px-2 py-1 mb-1')
            .attr('id', 'existing_doc_' + d.emp_doc_id);

        const $left = $('<div>').addClass('text-truncate')
            .append($('<i>').addClass('bi bi-file-earmark-check text-primary me-1'))
            .append($('<a>').attr({ href: APP_URL + '/' + d.file_path, target: '_blank' }).text(d.document_name))
            .append($('<span>').addClass('text-muted small ms-1').text(d.original_filename || ''));

        const $btn = $('<button>')
            .attr({ type: 'button', title: <?= tj('Remove this document') ?> })
            .addClass('btn btn-sm btn-outline-danger ms-2')
            .append($('<i>').addClass('bi bi-trash'))
            .on('click', () => markExtraDocRemoved(d.emp_doc_id));

        box.append($row.append($left, $btn));
    });
};

window.markExtraDocRemoved = function(id) {
    $('#existing_doc_' + id).remove();
    // Queued on the wizard form; the server soft-deletes it on save, after
    // verifying it belongs to this employee.
    $('#addEmployeeForm').append(
        `<input type="hidden" name="removed_extra_doc_ids[]" value="${id}">`
    );
};

window.showStep = function(n) {
    console.log("showStep called with n=" + n + ", current window.currentStep=" + window.currentStep);
    
    const steps = document.querySelectorAll(".wizard-step");
    if (!steps.length) return;
    
    // Update currentStep FIRST before any other operations
    window.currentStep = n;
    
    // Hide all steps
    steps.forEach(step => step.style.display = "none");
    
    // Show current step
    steps[n].style.display = "block";
    
    // Update Header Indicator (if element exists)
    const indicator = document.getElementById("stepIndicator");
    if (indicator) {
        indicator.innerText = <?= tj('Step {0} of {1}: {2}') ?>.replace('{0}', n + 1).replace('{1}', window.totalSteps).replace('{2}', window.stepTitles[n]);
    }
    
    // Update Progress Bar
    const percent = ((n + 1) / window.totalSteps) * 100;
    const progressBar = document.getElementById("wizardProgressBar");
    if (progressBar) {
        progressBar.style.width = `${percent}%`;
        progressBar.setAttribute("aria-valuenow", percent);
    }
    
    // Button Visibility Logic
    const prevBtn = document.getElementById("prevBtn");
    const nextBtn = document.getElementById("nextBtn");
    const saveBtn = document.getElementById("saveBtn");
    
    if (prevBtn && nextBtn && saveBtn) {
        // Previous Button: Hide on first step, show otherwise
        if (n === 0) {
            prevBtn.style.display = "none";
        } else {
            prevBtn.style.display = "inline-block";
        }
        
        // Next/Save Buttons:
        if (n === (window.totalSteps - 1)) {
            // Last step: Hide Next, Show Save
            nextBtn.style.display = "none";
            saveBtn.style.display = "inline-block";
        } else {
            // Middle steps: Show Next, Hide Save
            nextBtn.style.display = "inline-block";
            saveBtn.style.display = "none";
        }
    }
};

window.nextTab = function(n) {
    try {
        // If moving forward (n=1), validate current step first
        if (n === 1) {
            if (!window.validateForm()) {
                return false;
            }
        }
        
        // Update step index
        const nextStepIndex = window.currentStep + n;
        
        // Boundary checks
        if (nextStepIndex >= window.totalSteps) return false;
        if (nextStepIndex < 0) return false;
        
        window.showStep(nextStepIndex);
    } catch (err) {
        console.error("Wizard Error: " + err.message);
        Swal.fire(<?= tj('Error') ?>, <?= tj('An error occurred. Please try refreshing the page.') ?>, 'error');
    }
};

window.validateForm = function() {
    try {
        let valid = true;
        const steps = document.querySelectorAll(".wizard-step");
        if (!steps.length) return true; // Safety check
        
        const currentPane = steps[window.currentStep];
        if (!currentPane) return false;
        
        // Get required inputs in current pane
        const inputs = currentPane.querySelectorAll("input[required], select[required], textarea[required]");
        
        inputs.forEach(input => {
            if (!input.value.trim()) {
                input.classList.add("is-invalid");
                valid = false;
            } else {
                input.classList.remove("is-invalid");
            }
        });

        if (!valid) {
            let msgDiv = document.getElementById("add-employee-message");
            if (msgDiv) {
                msgDiv.innerHTML = '<div class="alert alert-warning py-2 mb-3"><i class="bi bi-exclamation-triangle-fill"></i> <?= htmlspecialchars(t('Please fill in all required fields.')) ?></div>';
                setTimeout(() => msgDiv.innerHTML = '', 5000);
            }
        }
        
        return valid;
    } catch (e) {
        console.error("Validation error:", e);
        return false;
    }
};

window.validateAllSteps = function() {
    try {
        let allValid = true;
        let firstInvalidStep = -1;
        const steps = document.querySelectorAll(".wizard-step");
        
        // Check each step for required fields
        steps.forEach((step, index) => {
            const inputs = step.querySelectorAll("input[required], select[required], textarea[required]");
            
            inputs.forEach(input => {
                if (!input.value.trim()) {
                    input.classList.add("is-invalid");
                    allValid = false;
                    if (firstInvalidStep === -1) {
                        firstInvalidStep = index;
                    }
                } else {
                    input.classList.remove("is-invalid");
                }
            });
        });
        
        if (!allValid) {
            window.showStep(firstInvalidStep);
            
            // Check if missing items are in the documents step (last step)
            if (firstInvalidStep === (window.totalSteps - 1)) {
                let missingDocs = [];
                if (!$('#cv_file').val() && $('#cv_file').attr('required')) missingDocs.push('CV/Resume');
                if (!$('#id_file').val() && $('#id_file').attr('required')) missingDocs.push('ID Copy');
                if (!$('#certificates_file').val() && $('#certificates_file').attr('required')) missingDocs.push('Certificates');
                
                if (missingDocs.length > 0) {
                    Swal.fire({
                        icon: 'warning',
                        title: <?= tj('Missing Documents') ?>,
                        text: <?= tj('Attach these to continue:') ?> + ' ' + missingDocs.join(', '),
                        confirmButtonColor: '#3085d6'
                    });
                }
            }
            return false;
        }
        
        return true;
    } catch (e) {
        console.error("Validation error:", e);
        return false;
    }
};

window.submitEmployeeForm = function() {
    if (!window.validateAllSteps()) return false;
    
    const employeeId = $('#employee_id').val();
    const isEditMode = employeeId && employeeId !== '';
    const apiUrl = isEditMode ? APP_URL + '/api/update_employee' : APP_URL + '/api/add_employee';
    
    let formData = new FormData(document.getElementById('addEmployeeForm'));
    const submitBtn = $('#saveBtn');
    const selectedProjectId = $('#project_id').val();   // capture before the modal resets the form

    $.ajax({
        url: apiUrl,
        type: 'POST',
        data: formData,
        contentType: false,
        processData: false,
        dataType: 'json',
        beforeSend: function() {
            submitBtn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm" role="status"></span> '+<?= tj('Saving...') ?>+'');
        },
        success: function(response) {
            if (response.success) {
                $('#addEmployeeModal').modal('hide');
                Swal.fire({
                    icon: 'success',
                    title: <?= tj('Success!') ?>,
                    text: response.message || <?= tj('Employee record saved successfully.') ?>,
                    confirmButtonText: <?= tj('OK') ?>,
                    confirmButtonColor: '#28a745'
                }).then(() => {
                    redirectAfterEmployeeSave(selectedProjectId);
                });
            } else {
                Swal.fire(<?= tj('Error') ?>, response.message, 'error');
                submitBtn.prop('disabled', false).html('<i class="bi bi-check-circle"></i> '+<?= tj('Save Employee') ?>+'');
            }
        },
        error: function() {
            Swal.fire(<?= tj('Error') ?>, <?= tj('An error occurred while saving.') ?>, 'error');
            submitBtn.prop('disabled', false).html('<i class="bi bi-check-circle"></i> '+<?= tj('Save Employee') ?>+'');
        }
    });
};

$(document).ready(function() {
    // Initialize others if needed
    // Reset wizard logic
    $('#addEmployeeModal').on('show.bs.modal', function () {
        if (!window.isEditingEmployee) {
            $('#addEmployeeForm')[0].reset();
            $('#employee_id').val('');
            $('#addEmployeeModalLabel').html('<i class="bi bi-plus-circle"></i> '+<?= tj('Add New Employee') ?>+'');
            resetEmpPhotoPreview();

            // Reset Documents Wizards
            $('#intro_letter_upload_div, #app_letter_upload_div, #other_doc_upload_div').addClass('d-none');
            $('#cv_file, #id_file, #certificates_file, #intro_letter_file, #app_letter_file').val('').removeClass('is-invalid');
            $('#cv_file, #id_file, #certificates_file').attr('required', true);
            $('#intro_letter_file, #app_letter_file').attr('required', false);
            $('#other_doc_attached').prop('checked', false);
            $('#extra_docs_rows').empty();
            $('#existing_extra_docs').empty();
            $('#addEmployeeForm input[name="removed_extra_doc_ids[]"]').remove();
            $('.existing-doc-link').remove();

            // Reset Department/Designation/Employment-Type/Payment-Frequency "Other" state
            toggleEmpOther('department_id', 'department_other_box', 'department_other', false);
            toggleEmpOther('designation_id', 'designation_other_box', 'designation_other', false);
            toggleEmpOther('employment_type_id', 'employment_type_other_box', 'employment_type_other', false);
            toggleEmpOther('payment_frequency', 'payment_frequency_other_box', 'payment_frequency_other', false);
            if (empWarehouseFilter) empWarehouseFilter.refresh();
        }
        window.currentStep = 0;
        window.showStep(0);
        $('#add-employee-message').html('');
    });
    
    $('#addEmployeeModal').on('hidden.bs.modal', function () {
        window.isEditingEmployee = false;
    });
});

// Narrow the Designation *filter* to the selected Department filter — mirrors
// rebuildDesignationOptions() used on the Add/Edit form, against the same
// window.EMP_DESIGNATIONS dataset (no round-trip needed).
function rebuildDesignationFilterOptions() {
    var $sel = $('#designationFilter');
    var deptNum = parseInt($('#departmentFilter').val(), 10);
    var current = String($sel.val() || '');

    var html = '<option value=""><?= htmlspecialchars(t('All Designations')) ?></option>';
    var currentStillValid = false;
    window.EMP_DESIGNATIONS.forEach(function (d) {
        if (isNaN(deptNum) || d.dept === deptNum) {
            var sel = (String(d.id) === current) ? ' selected' : '';
            if (sel) currentStillValid = true;
            html += '<option value="' + d.id + '"' + sel + '>' + $('<div>').text(d.name).html() + '</option>';
        }
    });

    if ($sel.hasClass('select2-hidden-accessible')) { $sel.select2('destroy'); }
    $sel.html(html);
    if (!currentStillValid) { $sel.val(''); }
    $sel.select2({ theme: 'bootstrap-5', width: '100%', allowClear: true, placeholder: <?= tj('All Designations') ?> });
}

function applyFilters() {
    const table = $('#employeesTable').DataTable();
    
    // Get filter values
    const status = $('#statusFilter').val();
    const department = $('#departmentFilter').val();
    const designation = $('#designationFilter').val();
    const empType = $('#employmentTypeFilter').val();
    const search = $('#searchEmployees').val().toLowerCase();

    // Log filter action


    // 1. Table Filtering
    if (status) {
        table.column(8).search('^' + status + '$', true, false);
    } else {
        table.column(8).search('');
    }
    
    if (department) {
        table.column(3).search(department);
    } else {
        table.column(3).search('');
    }
    
    if (designation) {
        // Find designation name from select
        const desText = $('#designationFilter option:selected').text();
        if (designation !== "") table.column(3).search(desText);
    }
    
    table.search(search).draw();

    // 2. Card Filtering
    $('.employee-card').each(function() {
        const card = $(this);
        const matchName = !search || card.data('name').includes(search);
        const matchStatus = !status || card.data('status') === status;
        const matchDept = !department || card.data('dept') == department;
        const matchDes = !designation || card.data('designation') == designation;
        const matchType = !empType || card.data('type') == empType;

        if (matchName && matchStatus && matchDept && matchDes && matchType) {
            card.fadeIn(200);
        } else {
            card.fadeOut(200);
        }
    });

    // Update statistics badge or message if no results in card view
    setTimeout(() => {
        const visibleCards = $('.employee-card:visible').length;
        if (visibleCards === 0 && $('#cardView:visible').length > 0) {
            if ($('#noCardsMsg').length === 0) {
                $('#cardView').after('<div id="noCardsMsg" class="text-center py-5"><i class="bi bi-search" style="font-size: 3rem; color: #ccc;"></i><h5 class="mt-3 text-muted"><?= t('No matching employees found') ?></h5></div>');
            }
        } else {
            $('#noCardsMsg').remove();
        }
    }, 300);
}

function clearFilters() {
    $('#statusFilter').val('');
    $('#departmentFilter').val('');
    $('#designationFilter').val('');
    $('#employmentTypeFilter').val('');
    $('#searchEmployees').val('');
    rebuildDesignationFilterOptions(); // department cleared — restore full designation list

    const table = $('#employeesTable').DataTable();
    table.search('').columns().search('').draw();

    // Reset cards
    $('.employee-card').fadeIn(200);
    $('#noCardsMsg').remove();
}

function editEmployee(employeeId) {
    // Log intent to edit


    // Set flag to prevent form reset
    window.isEditingEmployee = true;
    
    // Fetch employee data and populate wizard modal
    $.ajax({
        url: APP_URL + '/api/get_employee?id=' + employeeId,
        type: 'GET',
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                const emp = response.data;
                
                // Set employee ID for update mode
                $('#employee_id').val(emp.employee_id);
                
                // Change modal title
                $('#addEmployeeModalLabel').html('<i class="bi bi-pencil"></i> '+<?= tj('Edit Employee') ?>+'');
                
                // Step 0: Personal Information
                resetEmpPhotoPreview();
                if (emp.photo) {
                    $('#photo_preview_img').attr('src', APP_URL + '/' + emp.photo).removeClass('d-none');
                    $('#photo_preview_icon').addClass('d-none');
                }
                $('#first_name').val(emp.first_name || '');
                $('#middle_name').val(emp.middle_name || '');
                $('#last_name').val(emp.last_name || '');
                $('#gender').val(emp.gender || '');
                $('#date_of_birth').val(emp.date_of_birth || '');
                $('#marital_status').val(emp.marital_status || '');
                $('#national_id').val(emp.national_id || '');
                $('#passport_number').val(emp.passport_number || '');
                $('#notes').val(emp.notes || '');
                
                // Step 1: Employment Details
                $('#employee_number').val(emp.employee_number || '');
                $('#hire_date').val(emp.hire_date || '');
                $('#department_id').val(emp.department_id || '');
                $('#designation_id').val(emp.designation_id || '');
                $('#employment_type_id').val(emp.employment_type_id || '');
                $('#employment_status').val(emp.employment_status || '');
                populateReportingTo(emp);
                $('#work_location').val(emp.work_location || '');
                $('#project_id').val(emp.project_id || '');
                $('#warehouse_id').val(emp.warehouse_id || '');
                // Re-filter the warehouse list for the project just restored — the
                // modal's own binding only reacts to a live 'change' event, which
                // these two direct .val() calls don't fire. Order matters: both
                // values are set first so refresh() sees a self-consistent saved
                // pair and does not clear a legitimately-matching warehouse.
                if (empWarehouseFilter) empWarehouseFilter.refresh();
                $('#basic_salary').val(emp.basic_salary || '');
                $('#probation_end_date').val(emp.probation_end_date || '');
                $('#contract_end_date').val(emp.contract_end_date || '');
                
                // Handle Payment Frequency (including "Other"). The shown.bs.modal
                // handler runs toggleEmpOther afterwards to swap the dropdown for the
                // input when the value is a custom (non-standard) frequency.
                const standardFrequencies = ['monthly', 'biweekly', 'weekly', 'daily', 'hourly'];
                if (emp.payment_frequency && !standardFrequencies.includes(emp.payment_frequency)) {
                    $('#payment_frequency').val('other');
                    $('#payment_frequency_other').val(emp.payment_frequency);
                } else {
                    $('#payment_frequency').val(emp.payment_frequency || 'monthly');
                    $('#payment_frequency_other').val('');
                }

                $('#payment_method').val(emp.payment_method || 'bank');
                $('#currency').val(emp.currency || <?= json_encode(bmsCompanyCurrency()) ?>);
                $('#hourly_rate').val(emp.hourly_rate || '');
                $('#standard_working_hours').val(emp.standard_working_hours || 8);
                $('#social_security_number').val(emp.social_security_number || '');
                $('#tax_id').val(emp.tax_id || '');

                // Reset and Populate Benefits
                $('input[name="benefits[]"]').prop('checked', false);
                if (emp.benefits) {
                    try {
                        const benefits = JSON.parse(emp.benefits);
                        if (Array.isArray(benefits)) {
                            benefits.forEach(benefit => {
                                $(`input[name="benefits[]"][value="${benefit}"]`).prop('checked', true);
                            });
                        }
                    } catch (e) {
                        // Fallback if benefits is stored as comma string
                        emp.benefits.split(',').forEach(benefit => {
                            $(`input[name="benefits[]"][value="${benefit.trim()}"]`).prop('checked', true);
                        });
                    }
                }

                $('#email').val(emp.email || '');
                $('#phone').val(emp.phone || '');
                $('#alternate_phone').val(emp.alternate_phone || '');
                $('#emergency_contact').val(emp.emergency_contact || '');
                $('#emergency_contact_relationship').val(emp.emergency_contact_relationship || '');
                $('#emergency_contact_phone').val(emp.emergency_contact_phone || '');
                $('#emergency_contact_postal_address').val(emp.emergency_contact_postal_address || '');
                $('#emergency_contact_physical_address').val(emp.emergency_contact_physical_address || '');
                $('#emergency_contact_email').val(emp.emergency_contact_email || '');
                $('#physical_address').val(emp.physical_address || emp.address || '');
                $('#postal_address').val(emp.postal_address || '');

                // Location cascade prefill — matches stored names against the
                // defined lists; unmatched legacy values are kept as extra
                // options instead of being wiped.
                employeeLocationCascade.setValues({
                    country:  emp.country || <?= tj('Tanzania') ?>,
                    region:   emp.state || '',
                    district: emp.city || '',
                    ward:     emp.ward || '',
                    village:  emp.village || ''
                });
                
                // Step 4: Bank & Documents
                $('#bank_name').val(emp.bank_name || '');
                $('#account_holder_name').val(emp.account_holder_name || '');
                $('#bank_account').val(emp.bank_account || '');
                $('#bank_swift_code').val(emp.bank_swift_code || '');
                $('#bank_branch').val(emp.bank_branch || '');
                $('#mobile_money').val(emp.mobile_money || '');
                $('#additional_notes').val(emp.additional_notes || '');
                
                // --- Reset Documents Section ---
                $('#intro_letter_attached, #app_letter_attached, #other_doc_attached').prop('checked', false);
                $('#intro_letter_upload_div, #app_letter_upload_div, #other_doc_upload_div').addClass('d-none');
                $('#cv_file, #id_file, #certificates_file, #intro_letter_file, #app_letter_file').attr('required', false).val('');
                $('#extra_docs_rows').empty();
                $('#existing_extra_docs').empty();
                $('#addEmployeeForm input[name="removed_extra_doc_ids[]"]').remove();
                $('.existing-doc-link').remove();

                // --- Populate Documents Section ---
                // Mandatory docs are always visible now, but in edit mode we only require them if not already there
                $('#cv_file, #id_file, #certificates_file').attr('required', false);

                // Additional documents already on file — reveal the section so the
                // user can see what exists before adding more.
                if (emp.extra_docs && emp.extra_docs.length) {
                    $('#other_doc_attached').prop('checked', true);
                    $('#other_doc_upload_div').removeClass('d-none');
                    renderExistingExtraDocs(emp.extra_docs);
                }

                if (emp.documents) {
                    try {
                        const docs = JSON.parse(emp.documents);
                        
                        // Handle mandatory displays
                        if (docs.cv) $('#cv_file').closest('.col-md-4').append(`<div class="existing-doc-link mt-1 small"><i class="bi bi-file-earmark-check text-success"></i> <a href="${APP_URL}/${docs.cv}" target="_blank"><?= htmlspecialchars(t('Current CV')) ?></a></div>`);
                        else $('#cv_file').attr('required', true); // Still missing in DB? Make required

                        if (docs.id) $('#id_file').closest('.col-md-4').append(`<div class="existing-doc-link mt-1 small"><i class="bi bi-file-earmark-check text-success"></i> <a href="${APP_URL}/${docs.id}" target="_blank"><?= htmlspecialchars(t('Current ID')) ?></a></div>`);
                        else $('#id_file').attr('required', true);

                        if (docs.certificates) $('#certificates_file').closest('.col-md-4').append(`<div class="existing-doc-link mt-1 small"><i class="bi bi-file-earmark-check text-success"></i> <a href="${APP_URL}/${docs.certificates}" target="_blank"><?= htmlspecialchars(t('Current Certificates')) ?></a></div>`);
                        else $('#certificates_file').attr('required', true);

                        // Handle optional displays. 'other_doc' is no longer a
                        // single slot — extra documents are their own rows now.
                        const optionalMappings = {
                            'intro_letter': { check: '#intro_letter_attached', div: '#intro_letter_upload_div', input: '#intro_letter_file' },
                            'app_letter': { check: '#app_letter_attached', div: '#app_letter_upload_div', input: '#app_letter_file' }
                        };

                        for (const key in docs) {
                            if (docs[key] && optionalMappings[key]) {
                                const map = optionalMappings[key];
                                $(map.check).prop('checked', true);
                                $(map.div).removeClass('d-none');
                                $(map.input).attr('required', false);
                                $(map.div).append(`<div class="existing-doc-link mt-1 small"><i class="bi bi-file-earmark-check text-success"></i> <a href="${APP_URL}/${docs[key]}" target="_blank"><?= htmlspecialchars(t('Current File')) ?></a></div>`);
                            }
                        }
                    } catch (e) { console.error("Error parsing documents JSON", e); }
                } else {
                    // No documents at all? Make mandatory ones required
                    $('#cv_file, #id_file, #certificates_file').attr('required', true);
                }
                // -------------------------------
                
                // Clear validation errors
                $('#addEmployeeForm').find('.is-invalid').removeClass('is-invalid');
                $('#add-employee-message').html('');
                
                // Show modal and reset to first step
                window.currentStep = 0;
                window.showStep(0);
                $('#addEmployeeModal').modal('show');
            } else {
                window.isEditingEmployee = false;
                Swal.fire({
                    icon: 'error',
                    title: <?= tj('Load Error') ?>,
                    text: <?= tj('Error loading employee data:') ?> + ' ' + response.message
                });
            }
        },
        error: function(xhr, status, error) {
            window.isEditingEmployee = false;
            console.error('Error:', error);
            Swal.fire({
                icon: 'error',
                title: <?= tj('Server Error') ?>,
                text: <?= tj('Error loading employee data. Please try again.') ?>
            });
        }
    });
}

function updateStatus(employeeId, status) {
    // Log intent to update status
    $.post(APP_URL + '/api/log_audit', {
        action: 'update_status_intent',
        activity_type: 'update',
        entity_type: 'employee',
        entity_id: employeeId,
        description: `User initiated status update for employee (ID: ${employeeId}, New Status: ${status})`
    });

    const actionMap = {
        'active': 'activate',
        'probation': 'move to probation',
        'contract': 'change to contract',
        'on_leave': 'mark as on leave',
        'resigned': 'mark as resigned',
        'terminated': 'terminate'
    };
    
    const action = actionMap[status] || 'update';
    
    Swal.fire({
        title: <?= tj('Are you sure?') ?>,
        text: <?= tj('Do you want to') ?> + ' ' + action + ' this employee?',
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#3085d6',
        cancelButtonColor: '#aaa',
        confirmButtonText: <?= tj('Yes, ') ?> + action + ' them!'
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: APP_URL + '/api/update_employee_status',
                type: 'POST',
                data: { 
                    employee_id: employeeId,
                    status: status
                },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: <?= tj('Success!') ?>,
                            text: response.message || <?= tj('Employee status updated.') ?>,
                            confirmButtonText: <?= tj('OK') ?>,
                            confirmButtonColor: '#28a745'
                        }).then(() => {
                            location.reload();
                        });
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: <?= tj('Update Failed') ?>,
                            text: response.message
                        });
                    }
                },
                error: function(xhr, status, error) {
                    console.error('Error:', error);
                    Swal.fire({
                        icon: 'error',
                        title: <?= tj('Server Error') ?>,
                        text: <?= tj('Error updating status. Please try again.') ?>
                    });
                }
            });
        }
    });
}

function confirmInactivate(employeeId, employeeName) {
    var safeName = $('<div>').text(employeeName).html();
    Swal.fire({
        title: <?= tj('Inactivate Employee?') ?>,
        html:
            '<p class="text-start mb-3"><?= htmlspecialchars(t('This deactivates')) ?> <strong>' + safeName + '</strong> everywhere ' +
            '(attendance, leave, payroll, reporting). Nothing is deleted — every past record stays intact, ' +
            ''+<?= tj('and they can be reactivated later from Inactive Employees.') ?>+'</p>' +
            '<div class="text-start mb-2">' +
            '  <label class="form-label small fw-bold"><?= t('Reason') ?></label>' +
            '  <select id="inactivate_outcome" class="form-select form-select-sm mb-2">' +
            '    <option value="terminated"><?= htmlspecialchars(t('Contract Terminated')) ?></option>' +
            '    <option value="resigned"><?= htmlspecialchars(t('Resigned')) ?></option>' +
            '    <option value="failed_probation"><?= htmlspecialchars(t('Failed Probation')) ?></option>' +
            '  </select>' +
            '  <textarea id="inactivate_reason" class="form-control form-control-sm" rows="2" placeholder="<?= t('Optional note...') ?>"></textarea>' +
            '</div>',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#aaa',
        confirmButtonText: <?= tj('Yes, inactivate') ?>,
        focusConfirm: false,
        preConfirm: () => ({
            outcome: document.getElementById('inactivate_outcome').value,
            reason: document.getElementById('inactivate_reason').value
        })
    }).then((result) => {
        if (result.isConfirmed) {
            $.ajax({
                url: APP_URL + '/api/inactivate_employee',
                method: 'POST',
                data: { employee_id: employeeId, outcome: result.value.outcome, reason: result.value.reason },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        Swal.fire({
                            icon: 'success',
                            title: <?= tj('Success!') ?>,
                            text: <?= tj('Employee has been inactivated.') ?>,
                            confirmButtonText: <?= tj('OK') ?>,
                            confirmButtonColor: '#28a745'
                        }).then(() => {
                            location.reload();
                        });
                    } else {
                        Swal.fire({
                            icon: 'error',
                            title: <?= tj('Inactivate Failed') ?>,
                            text: response.message
                        });
                    }
                },
                error: function(xhr, status, error) {
                    console.error('Error:', error);
                    Swal.fire({
                        icon: 'error',
                        title: <?= tj('Server Error') ?>,
                        text: <?= tj('Error inactivating employee. Please try again.') ?>
                    });
                }
            });
        }
    });
}

function toggleView(viewType) {
    const isMobile = window.innerWidth <= 767;
    // On mobile, always force card view
    if (isMobile) viewType = 'card';

    const tableView = $('#tableView');
    const cardView = $('#cardView');
    const tableBtn = $('#btn-table-view');
    const cardBtn = $('#btn-card-view');

    if (viewType === 'table') {
        tableView.removeClass('d-none');
        cardView.addClass('d-none');
        tableBtn.css({'background-color': '#f8f9fa', 'font-weight': 'bold'});
        cardBtn.css({'background-color': '#fff', 'font-weight': 'normal'});
    } else {
        tableView.addClass('d-none');
        cardView.removeClass('d-none');
        cardBtn.css({'background-color': '#f8f9fa', 'font-weight': 'bold'});
        tableBtn.css({'background-color': '#fff', 'font-weight': 'normal'});
    }

    // Only persist desktop preference
    if (!isMobile) localStorage.setItem('employeesView', viewType);
}

// Load view on page load
$(document).ready(function() {
    const savedView = window.innerWidth <= 767 ? 'card' : (localStorage.getItem('employeesView') || 'table');
    toggleView(savedView);
});

// Enforce card on mobile when orientation/size changes
$(window).on('resize', function() {
    if (window.innerWidth <= 767) toggleView('card');
});

function printEmployees() {
    $.post(APP_URL + '/api/log_audit', {
        action: 'print_list',
        activity_type: 'print',
        entity_type: 'employee',
        description: 'Printed employee list'
    }).always(function() {
        window.print();
    });
}

function exportEmployees() {
    $.post(APP_URL + '/api/log_audit', {
        action: 'export_list',
        activity_type: 'export',
        entity_type: 'employee',
        description: 'Exported employee list'
    });
    // Trigger DataTable export
    $('#employeesTable').DataTable().button('.buttons-excel').trigger();
}

function downloadTemplate() {
    // Log template download
    $.post(APP_URL + '/api/log_audit', {
        action: 'download_template',
        activity_type: 'export',
        entity_type: 'employee',
        description: 'Downloaded employee import template'
    });

    // Create a CSV template file
    const headers = [
        'employee_number', 'first_name', 'middle_name', 'last_name', 'gender',
        'date_of_birth', 'email', 'phone', 'emergency_contact', 'address',
        'city', 'country', 'national_id', 'hire_date', 'department_id',
        'designation_id', 'employment_type_id', 'employment_status',
        'basic_salary', 'currency', 'payment_frequency', 'payment_method'
    ];
    
    const csvContent = "data:text/csv;charset=utf-8," + headers.join(',') + "\nEMP-001,John,,Doe,male,1990-01-15,john.doe@company.com,+255123456789,Emergency: +255987654321,123 Main St,Dar es Salaam,Tanzania,123456789,2023-01-01,1,1,1,active,500000,<?= htmlspecialchars(bmsCompanyCurrency()) ?>,monthly,bank";
    const encodedUri = encodeURI(csvContent);
    const link = document.createElement("a");
    link.setAttribute("href", encodedUri);
    link.setAttribute("download", "employees_import_template.csv");
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
}
</script>

<style>
/* Wizard footer (Back/Cancel/Next) carries z-index:2000; without this the open
   Select2 option list paints BELOW it, so the footer bar hides/blocks the lower
   options. Select2 appends its open dropdown into the modal (dropdownParent), so
   lifting the open dropdown above the footer keeps every option visible and
   clickable. Select2 also auto-flips the list upward when a field sits close to
   the footer and there isn't room below. */
#addEmployeeModal .select2-container--open { z-index: 2100 !important; }
#addEmployeeModal .select2-dropdown { z-index: 2100 !important; }

.card.custom-stat-card {
    background-color: #d1e7dd !important;
    border-color: #badbcc !important;
    transition: transform 0.2s;
    border-radius: 12px;
}
.card.custom-stat-card:hover { transform: translateY(-3px); }
.card.custom-stat-card h4, 
.card.custom-stat-card p, 
.card.custom-stat-card i {
    color: #0f5132 !important;
    font-weight: 600;
}
.bg-success-soft { background-color: #d1e7dd !important; }

.card {
    box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075);
    border: 1px solid rgba(0, 0, 0, 0.125);
}

.card-header {
    border-bottom: 1px solid rgba(0, 0, 0, 0.125);
}

.dropdown-menu {
    font-size: 0.875rem;
    min-width: 200px;
}

.dropdown-item {
    padding: 0.25rem 1rem;
}

.dropdown-item i {
    width: 18px;
    margin-right: 0.5rem;
}

/* Premium Button Hover Effect */
.action-btn-premium {
    transition: all 0.3s ease !important;
}

.action-btn-premium:hover {
    background-color: #0d6efd !important;
    color: white !important;
    border-color: #0d6efd !important;
    box-shadow: 0 4px 8px rgba(13, 110, 253, 0.3) !important;
    transform: translateY(-2px);
}

.action-btn-premium:hover i {
    color: white !important;
}

.btn-primary:hover {
    background-color: #0b5ed7 !important;
    box-shadow: 0 4px 12px rgba(13, 110, 253, 0.45) !important;
}

.table td, .table th {
    padding: 0.75rem;
    vertical-align: middle;
}
#employeesTable {
    width: 100% !important;
}

.badge {
    font-size: 0.75em;
}

/* Statistics cards */
.card.bg-primary,
.card.bg-success,
.card.bg-info,
.card.bg-warning {
    border: none;
}

/* Card view styling */
#cardView .card {
    transition: all 0.3s cubic-bezier(.25,.8,.25,1);
    border: 1px solid rgba(0,0,0,0.08);
    border-radius: 15px;
    overflow: hidden;
}

#cardView .card:hover {
    transform: translateY(-8px);
    box-shadow: 0 14px 28px rgba(0,0,0,0.1), 0 10px 10px rgba(0,0,0,0.08);
}

#cardView .card-header {
    background-color: #f8f9fa;
    border-bottom: 1px solid rgba(0,0,0,0.05);
    padding: 1rem;
}

#cardView .card-footer {
    background-color: #fff;
    border-top: 1px solid rgba(0,0,0,0.05);
    padding: 0.75rem 1rem;
}

/* Avatar placeholder */
.avatar-placeholder {
    background: linear-gradient(45deg, #0d6efd, #0b5ed7);
    font-weight: bold;
}

/* Tab styling */
.nav-tabs .nav-link {
    font-size: 0.85rem;
    padding: 0.5rem 1rem;
}

.nav-tabs .nav-link.active {
    font-weight: 600;
}

/* Print styles */
@media print {
    .navbar, .card-header, .btn, .dropdown, .dataTables_length, 
    .dataTables_filter, .dataTables_info, .dataTables_paginate, 
    .dt-buttons {
        display: none !important;
    }
    
    .card {
        border: none;
        box-shadow: none;
    }
    
    .card-body {
        padding: 0;
    }
    
    table {
        width: 100% !important;
    }
}

/* Responsive adjustments */
@media (max-width: 767px) {
    .page-top-navbar, .navbar {
        position: sticky;
        top: 0;
        z-index: 1020;
    }
    .d-flex.justify-content-between.align-items-center {
        flex-direction: column;
        gap: 1rem;
    }
    
    #cardView .col-xl-3 {
        flex: 0 0 100%;
        max-width: 100%;
    }
    
    .modal-dialog {
        margin: 0.5rem;
    }
    
    .nav-tabs {
        flex-wrap: nowrap;
        overflow-x: auto;
    }
    
    .nav-tabs .nav-item {
        white-space: nowrap;
    }
}

@media (max-width: 576px) {
    .btn-group {
        width: 100%;
        margin-top: 0.5rem;
    }
    
    .btn-group .btn {
        flex: 1;
    }
    
    .table-responsive {
        font-size: 0.85rem;
    }
}

.custom-code {
    color: #0f5132 !important;
    background-color: #d1e7dd !important;
    padding: 2px 4px;
    border-radius: 4px;
}
.card {
    border: 1px solid rgba(0, 0, 0, 0.125);
}

.table thead th {
    background-color: #f8f9fa !important;
    color: #212529 !important;
    border: 1px solid #dee2e6 !important;
    font-weight: 600;
}

/* Print styles */
@media print {
    #printHeader {
        display: block !important;
        margin-bottom: 10px;
        padding-bottom: 5px;
    }
    
    .container-fluid {
        margin-top: 0 !important;
        padding-top: 0 !important;
    }
    
    .d-print-none, 
    .navbar, 
    .card-header, 
    .btn, 
    .dropdown, 
    .dataTables_length, 
    .dataTables_filter, 
    .dataTables_info, 
    .dataTables_paginate, 
    .dt-buttons,
    .breadcrumb {
        display: none !important;
    }
    
    .card {
        border: none !important;
        box-shadow: none !important;
    }
    
    .card-body {
        padding: 0 !important;
    }
    
    .table {
        font-size: 11px;
        width: 100%;
    }
    
    .table thead th {
        background-color: #f8f9fa !important;
        border: 1px solid #000 !important;
        padding: 8px 4px !important;
        font-weight: bold;
    }
    
    .table td {
        border: 1px solid #ddd !important;
        padding: 6px 4px !important;
    }
    
    tr {
        page-break-inside: avoid;
    }

    /* First page was showing no employee data — same shared-rule cause
       fixed across every other list/report page: the global responsive.css
       rule `.card { page-break-inside: avoid }` applies to every .card on
       every printed page. This page's table card can grow tall with many
       employees, so "never break inside it" pushed the whole card to page
       2, leaving page 1 with just the header/stats. Scoped override so
       only this page's table card is affected. */
    .print-flow-card {
        page-break-inside: auto !important;
        break-inside: auto !important;
    }

    .table th:last-child,
    .table td:last-child {
        display: none !important;
    }

    /* Page Margin & Footer Protection */
    @page {
        margin-bottom: 80px !important;
        margin-top: 30px !important;
    }

    .fixed-print-footer { 
        position: fixed; 
        bottom: 0; 
        left: 0; 
        right: 0; 
        width: 100%;
        text-align: center;
        background: white !important;
        padding-bottom: 15px;
        z-index: 9999;
    }

    tfoot {
        display: table-footer-group !important;
    }

    .table {
        border-collapse: collapse !important;
    }
}
</style>

<?php
// Include the footer
include("footer.php");

?>
<script>
// Check for edit_id in URL to auto-open modal
$(document).ready(function() {
    // Log View Action
    $.post(APP_URL + '/api/log_audit', {
        action: 'view_list',
        activity_type: 'view',
        entity_type: 'employee',
        description: 'Viewed employee list page'
    });

    const urlParams = new URLSearchParams(window.location.search);
    const editId = urlParams.get('edit_id');
    const action = urlParams.get('action');
    // Project context resolved server-side (clean URL: ?project=<id>&back=<tab>).
    const projLock  = <?= $proj_ctx_id ?: 'null' ?>;   // opened from inside a project → lock onto it
    const projName  = <?= json_encode($proj_ctx_name) ?>;
    window.__projReturnUrl = <?= $proj_ctx_return !== '' ? json_encode($proj_ctx_return) : 'null' ?>;  // return here after save

    // After a successful create/edit: if a project is selected on the form, go
    // straight to that project's Staff tab; otherwise return to the project we
    // came from (if any), else just refresh the list.
    window.redirectAfterEmployeeSave = function(pidArg) {
        // pidArg is captured before the modal resets the form; fall back to the
        // live field for handlers that don't reset before redirecting.
        const pid = ((pidArg != null ? pidArg : $('#project_id').val()) || '').toString().trim();
        if (pid) {
            window.location.href = '<?= getUrl('project_view') ?>?id=' + encodeURIComponent(pid) + '&tab=staff';
        } else if (window.__projReturnUrl) {
            window.location.href = window.__projReturnUrl;
        } else {
            location.reload();
        }
    };

    // When opened from a project, force the project field to that project and lock it.
    function lockEmpProject() {
        if (!projLock) return;
        const $sel = $('#project_id');
        if (!$sel.length) return;
        if ($sel.find('option[value="' + projLock + '"]').length === 0) {
            const label = projName || ('Project #' + projLock);
            $sel.append(new Option(label, projLock, true, true));
        }
        $sel.val(projLock).trigger('change');
        $sel.prop('disabled', true).trigger('change.select2');
        const $form = $sel.closest('form');
        if ($form.find('input[type=hidden][name="project_id"]').length === 0) {
            $('<input type="hidden" name="project_id">').val(projLock).appendTo($form);
        }
    }
    $('#addEmployeeModal').on('shown.bs.modal', lockEmpProject);

    if (editId) {
        // Small delay to ensure functions are loaded
        setTimeout(function() {
            if (typeof editEmployee === 'function') {
                editEmployee(editId);
            }
        }, 300);
    } else if (action === 'new') {
        setTimeout(function() {
            $('#addEmployeeModal').modal('show');
        }, 500);
    }

    // Pre-apply a filter when arriving from a cross-link (e.g. the "employees
    // using this" count on Departments/Designations/Employment Types).
    const qsDept = urlParams.get('department_id');
    const qsDesig = urlParams.get('designation_id');
    const qsEmpType = urlParams.get('employment_type_id');
    if (qsDept || qsDesig || qsEmpType) {
        setTimeout(function() {
            if (qsDept) $('#departmentFilter').val(qsDept).trigger('change');
            if (qsEmpType) $('#employmentTypeFilter').val(qsEmpType).trigger('change');
            if (qsDesig) {
                rebuildDesignationFilterOptions();
                $('#designationFilter').val(qsDesig).trigger('change');
            }
            applyFilters();
        }, 400);
    }

    // Delegate clicks for table actions (View, Attendance, Payroll)
    $('#employeesTable').on('click', '.dropdown-item', function() {
        const text = $(this).text().trim();
        const href = $(this).attr('href');
        if (href && href !== '#' && !href.startsWith('javascript:')) {
            $.post(APP_URL + '/api/log_audit', {
                action: 'click_action',
                activity_type: 'view',
                entity_type: 'employee',
                description: `User clicked '${text}' in employee list`
            });
  