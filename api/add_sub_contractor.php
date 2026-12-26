<?php
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/permissions.php';
require_once __DIR__ . '/../core/actor_account.php';
require_once __DIR__ . '/../core/form_lookups.php';
require_once __DIR__ . '/../core/code_generator.php';
global $pdo;

// Check if user is logged in
if (!isAuthenticated()) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}

// Check permission dynamically (Using suppliers permission as blueprint)
if (!canCreate('suppliers')) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Access Denied: You do not have permission to add sub-contractors')]);
    exit();
}

// Get POST data
$supplier_name = trim($_POST['supplier_name'] ?? '');
$company_name = trim($_POST['company_name'] ?? '');
$acronym = trim($_POST['acronym'] ?? '');
$supplier_type = trim($_POST['supplier_type'] ?? '');
$contact_person = trim($_POST['contact_person'] ?? '');
$contact_title = trim($_POST['contact_title'] ?? '');
$email = trim($_POST['email'] ?? '');
$company_email = trim($_POST['company_email'] ?? '');
$phone = trim($_POST['phone'] ?? '');
$mobile = trim($_POST['mobile'] ?? '');
$fax = trim($_POST['fax'] ?? '');
$website = trim($_POST['website'] ?? '');
$address = trim($_POST['address'] ?? '');
$postal_address = trim($_POST['postal_address'] ?? '');
$ward = trim($_POST['ward'] ?? '');
$village = trim($_POST['village'] ?? '');
$city = trim($_POST['city'] ?? '');
$state = trim($_POST['state'] ?? '');
$country = trim($_POST['country'] ?? 'Tanzania');
$postal_code = trim($_POST['postal_code'] ?? '');
$tax_id = trim($_POST['tax_id'] ?? '');
$vat_number = trim($_POST['vat_number'] ?? '');
$default_wht_rate_id = !empty($_POST['default_wht_rate_id']) ? (int)$_POST['default_wht_rate_id'] : null;
$payment_terms = trim($_POST['payment_terms'] ?? '');
$currency = trim($_POST['currency'] ?? bmsCompanyCurrency());
$bank_name = trim($_POST['bank_name'] ?? '');
$bank_account = trim($_POST['bank_account'] ?? '');
$bank_address = trim($_POST['bank_address'] ?? '');
$category_id = !empty($_POST['category_id']) ? $_POST['category_id'] : null;
$project_id = !empty($_POST['project_id']) ? $_POST['project_id'] : null;
$description = trim($_POST['description'] ?? '');
$year = trim($_POST['year'] ?? date('Y'));
$status = $_POST['status'] ?? 'active';
$credit_limit = trim($_POST['credit_limit'] ?? '0.00');

// Handle "Other" custom values
if (empty($year) || $year === 'other') {
    $year = trim($_POST['year_other'] ?? date('Y'));
}
if (empty($payment_terms) || $payment_terms === 'other') {
    $payment_terms = trim($_POST['payment_terms_other'] ?? '');
}
if (empty($currency) || $currency === 'other') {
    $currency = trim($_POST['currency_other'] ?? bmsCompanyCurrency());
}
$currency = bmsEnforceDocCurrency($currency);   // non-TZS company: always its own currency (core/currency.php)
if ($supplier_type === 'other') {
    $supplier_type = trim($_POST['supplier_type_other'] ?? '');
}
// Category "Other" — create the category on the fly if a new name was typed.
if ($category_id === 'other' || (empty($category_id) && !empty(trim($_POST['category_other'] ?? '')))) {
    $cat_other = trim($_POST['category_other'] ?? '');
    if ($cat_other !== '') {
        $cc = $pdo->prepare("SELECT category_id FROM supplier_categories WHERE LOWER(category_name)=LOWER(?) AND status='active'");
        $cc->execute([$cat_other]);
        $cid = $cc->fetchColumn();
        if ($cid) { $category_id = $cid; }
        else {
            $pdo->prepare("INSERT INTO supplier_categories (category_name, status, created_at) VALUES (?, 'active', NOW())")->execute([$cat_other]);
            $category_id = $pdo->lastInsertId();
        }
    } else { $category_id = null; }
}

// Self-growing dropdowns: persist any newly-typed value so it appears next time.
$lk_uid = (int)($_SESSION['user_id'] ?? 0) ?: null;
upsertFormLookup($pdo, 'sub_contractor_type', $supplier_type, $lk_uid);
upsertFormLookup($pdo, 'payment_terms',       $payment_terms, $lk_uid);
upsertFormLookup($pdo, 'currency',            $currency,      $lk_uid);

// Validate required fields
if (empty($supplier_name)) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Sub-Contractor name is required')]);
    exit();
}

// Phase E — project-scope gate
if (!empty($project_id) && function_exists('userCan') && !userCan('project', (int)$project_id)) {
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access denied: project not in your scope.')]);
    exit();
}

// Check if sub-contractor already exists (by name)
$check_query = "SELECT supplier_id, supplier_name, company_name FROM sub_contractors WHERE supplier_name = ? AND status != 'deleted'";
$check_params = [$supplier_name];

// Also check company name if provided
if (!empty($company_name)) {
    $check_query = "SELECT supplier_id, supplier_name, company_name FROM sub_contractors WHERE (supplier_name = ? OR company_name = ?) AND status != 'deleted'";
    $check_params = [$supplier_name, $company_name];
}

$check_stmt = $pdo->prepare($check_query);
$check_stmt->execute($check_params);
$existing = $check_stmt->fetch();

if ($existing) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Sub-Contractor already exists with this name or company name')]);
    exit();
}

// Sub-contractor code is generated inside the transaction below (gap-free, sequential).

// Insert new sub-contractor
$insert_stmt = $pdo->prepare("
    INSERT INTO sub_contractors (
        supplier_name, company_name, acronym, supplier_type, year, contact_person, contact_title,
        email, company_email, phone, mobile, fax, website, address, postal_address, ward, village,
        city, state, country, postal_code, tax_id, vat_number, default_wht_rate_id, payment_terms,
        currency, bank_name, bank_account, bank_address, category_id,
        project_id, credit_limit, description, status, supplier_code, created_by, created_at, updated_at
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
");

try {
    $pdo->beginTransaction();
    // Company-prefixed sequential code, e.g. BFS-SBC-0001 (shares this txn → no gaps).
    $supplier_code = nextCode($pdo, 'SBC');
    $insert_stmt->execute([
        $supplier_name, $company_name, $acronym, $supplier_type, $year, $contact_person, $contact_title,
        $email, $company_email, $phone, $mobile, $fax, $website, $address, $postal_address, $ward, $village,
        $city, $state, $country, $postal_code, $tax_id, $vat_number, $default_wht_rate_id, $payment_terms,
        $currency, $bank_name, $bank_account, $bank_address, $category_id,
        $project_id, $credit_limit, $description, $status, $supplier_code, $_SESSION['user_id']
    ]);

    $supplier_id = $pdo->lastInsertId();
    ensureActorLedgerAccount($pdo, 'sub_contractor', (int) $supplier_id, $supplier_name);

    // Mirror the primary project into the junction table. The project-side views
    // (Project > Procurement > Sub-Contractors) read sub_contractor_projects only,
    // so without this row the new sub-contractor is invisible inside its own project.
    if (!empty($project_id)) {
        $pdo->prepare("INSERT IGNORE INTO sub_contractor_projects (supplier_id, project_id, assigned_by) VALUES (?, ?, ?)")
            ->execute([(int) $supplier_id, (int) $project_id, $_SESSION['user_id']]);
    }

    $pdo->commit();

    // Handle Logo Upload
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = __DIR__ . '/../uploads/parties/sub_contractors/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);
        
        $ext = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
        $filename = 'logo_' . $supplier_id . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
        $target_path = $upload_dir . $filename;
        assertUploadWithinQuota($pdo, (int)$_FILES['logo']['size']);
        if (move_uploaded_file($_FILES['logo']['tmp_name'], $target_path)) {
            require_once __DIR__ . '/../core/photo_upload.php';
            bmsRedrawPhoto($target_path);   // hidden code and location out; an unreadable type stays as it came
            $logo_path = 'uploads/parties/sub_contractors/' . $filename;
            $pdo->prepare("UPDATE sub_contractors SET logo_path = ? WHERE supplier_id = ?")->execute([$logo_path, $supplier_id]);
        }
    }
    
    // Log the action
    logActivity($pdo, $_SESSION['user_id'], "Created sub-contractor: $supplier_name");
    
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true, 
        'message' => t('Sub-Contractor added successfully'),
        'sub_contractor_id' => $supplier_id,
        'sub_contractor_code' => $supplier_code
    ]);
    
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Error: ') . $e->getMessage()]);
}
