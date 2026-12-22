<?php
// scope-audit: skip — bulk import utility; supplier data is global
require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/permissions.php';
require_once __DIR__ . '/../core/code_generator.php';
require_once __DIR__ . '/../core/actor_account.php';
global $pdo;

// Check if user is logged in
if (!isAuthenticated()) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Unauthorized access')]);
    exit();
}

// Check permission dynamically
if (!canCreate('suppliers')) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Access Denied: You do not have permission to import suppliers')]);
    exit();
}

// Check if file was uploaded
if (!isset($_FILES['import_file']) || $_FILES['import_file']['error'] !== UPLOAD_ERR_OK) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Please select a file to upload')]);
    exit();
}

// Validate file type
$file_type = $_FILES['import_file']['type'];
$allowed_types = ['text/csv', 'application/vnd.ms-excel', 'text/plain'];
if (!in_array($file_type, $allowed_types)) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Only CSV files are allowed')]);
    exit();
}

// Validate file size (max 5MB)
$max_size = 5 * 1024 * 1024; // 5MB in bytes
if ($_FILES['import_file']['size'] > $max_size) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('File size exceeds 5MB limit')]);
    exit();
}

// Get import action
$import_action = $_POST['import_action'] ?? 'add_new';
$skip_errors = isset($_POST['skip_errors']) && $_POST['skip_errors'] == 'on';

// Process CSV file
$file_path = $_FILES['import_file']['tmp_name'];
$handle = fopen($file_path, 'r');

if (!$handle) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Unable to open file')]);
    exit();
}

// Get header row
$headers = fgetcsv($handle, escape: '\\');
if (!$headers) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('Empty CSV file')]);
    fclose($handle);
    exit();
}

// Expected headers
$expected_headers = [
    'supplier_name', 'company_name', 'contact_person', 'contact_title',
    'email', 'phone', 'mobile', 'fax', 'website', 'address', 'city',
    'state', 'country', 'postal_code', 'tax_id', 'vat_number',
    'payment_terms', 'currency', 'bank_name', 'bank_account',
    'bank_address', 'description', 'status'
];

// Validate headers
$missing_headers = array_diff($expected_headers, $headers);
if (!empty($missing_headers)) {
    fclose($handle);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => strtr(t('Invalid CSV format. Missing headers: {0}'), ['{0}' => (implode(', ',$missing_headers))])]);
    exit();
}

// Map headers to indexes
$header_indexes = array_flip($headers);

// Process rows
$results = [
    'total_rows' => 0,
    'successful' => 0,
    'failed' => 0,
    'skipped' => 0,
    'errors' => []
];

// Prepare insert statement
$insert_stmt = $pdo->prepare("
    INSERT INTO suppliers (
        supplier_name, company_name, contact_person, contact_title,
        email, phone, mobile, fax, website, address, city, state,
        country, postal_code, tax_id, vat_number, payment_terms,
        currency, bank_name, bank_account, bank_address, description,
        status, supplier_code, created_by, created_at, updated_at
    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
");

// Prepare update statement
$update_stmt = $pdo->prepare("
    UPDATE suppliers SET
        company_name = ?, contact_person = ?, contact_title = ?,
        email = ?, phone = ?, mobile = ?, fax = ?, website = ?, 
        address = ?, city = ?, state = ?, country = ?, postal_code = ?, 
        tax_id = ?, vat_number = ?, payment_terms = ?, currency = ?, 
        bank_name = ?, bank_account = ?, bank_address = ?, description = ?,
        status = ?, updated_by = ?, updated_at = NOW()
    WHERE supplier_name = ? AND status != 'deleted'
");

// Helper function to clean phone numbers
if (!function_exists('clean_phone')) {
    function clean_phone($phone) {
        $phone = preg_replace('/[^0-9]/', '', $phone);
        if (strlen($phone) == 9) {
            return '255' . $phone;
        }
        return $phone;
    }
}

$row_number = 0;
while (($row = fgetcsv($handle, escape: '\\')) !== false) {
    $row_number++;
    $results['total_rows']++;
    
    // Skip empty rows
    if (empty(array_filter($row))) {
        $results['skipped']++;
        continue;
    }
    
    // Get values from row
    $supplier_name = trim($row[$header_indexes['supplier_name']] ?? '');
    $company_name = trim($row[$header_indexes['company_name']] ?? '');
    $contact_person = trim($row[$header_indexes['contact_person']] ?? '');
    $contact_title = trim($row[$header_indexes['contact_title']] ?? '');
    $email = trim($row[$header_indexes['email']] ?? '');
    $phone = clean_phone(trim($row[$header_indexes['phone']] ?? ''));
    $mobile = clean_phone(trim($row[$header_indexes['mobile']] ?? ''));
    $fax = trim($row[$header_indexes['fax']] ?? '');
    $website = trim($row[$header_indexes['website']] ?? '');
    $address = trim($row[$header_indexes['address']] ?? '');
    $city = trim($row[$header_indexes['city']] ?? '');
    $state = trim($row[$header_indexes['state']] ?? '');
    $country = trim($row[$header_indexes['country']] ?? 'Tanzania');
    $postal_code = trim($row[$header_indexes['postal_code']] ?? '');
    $tax_id = trim($row[$header_indexes['tax_id']] ?? '');
    $vat_number = trim($row[$header_indexes['vat_number']] ?? '');
    $payment_terms = trim($row[$header_indexes['payment_terms']] ?? '');
    $currency = bmsEnforceDocCurrency(trim($row[$header_indexes['currency']] ?? bmsCompanyCurrency()));   // core/currency.php
    $bank_name = trim($row[$header_indexes['bank_name']] ?? '');
    $bank_account = trim($row[$header_indexes['bank_account']] ?? '');
    $bank_address = trim($row[$header_indexes['bank_address']] ?? '');
    $description = trim($row[$header_indexes['description']] ?? '');
    $status = trim($row[$header_indexes['status']] ?? 'active');
    
    // Validate required field
    if (empty($supplier_name)) {
        $error = strtr(t('Row {0}: Supplier name is required'), ['{0}' => $row_number]);
        $results['errors'][] = $error;
        
        if ($skip_errors) {
            $results['skipped']++;
            continue;
        } else {
            break;
        }
    }
    
    // Validate email if provided
    if (!empty($email) && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = strtr(t('Row {0}: Invalid email address: {1}'), ['{0}' => $row_number, '{1}' => $email]);
        $results['errors'][] = $error;
        
        if ($skip_errors) {
            $results['skipped']++;
            continue;
        } else {
            break;
        }
    }
    
    try {
        // Check if supplier exists
        $check_stmt = $pdo->prepare("SELECT supplier_id FROM suppliers WHERE supplier_name = ? AND status != 'deleted'");
        $check_stmt->execute([$supplier_name]);
        $existing_supplier = $check_stmt->fetch();
        
        if ($existing_supplier && $import_action !== 'add_new') {
            // Update existing supplier
            if ($import_action === 'update_existing' || $import_action === 'add_update') {
                $update_stmt->execute([
                    $company_name, $contact_person, $contact_title,
                    $email, $phone, $mobile, $fax, $website, $address,
                    $city, $state, $country, $postal_code, $tax_id,
                    $vat_number, $payment_terms, $currency, $bank_name,
                    $bank_account, $bank_address, $description, $status,
                    $_SESSION['user_id'], $supplier_name
                ]);
                // Same as editing a supplier: upgrade a legacy "SUPxxxxYYMM" code to the company format.
                $sid = (int)$existing_supplier['supplier_id'];
                $scur = $pdo->prepare("SELECT supplier_code FROM suppliers WHERE supplier_id = ?");
                $scur->execute([$sid]);
                $oldSupCode = (string)$scur->fetchColumn();
                $newSupCode = codeForEdit($pdo, 'SUP', $oldSupCode, 'SUP\\d+', 'suppliers', $sid);
                if ($newSupCode !== $oldSupCode) {
                    $pdo->prepare("UPDATE suppliers SET supplier_code = ? WHERE supplier_id = ?")->execute([$newSupCode, $sid]);
                }
                logAudit($pdo, $_SESSION['user_id'], 'update_supplier', [
                    'activity_type' => 'supplier', 'entity_type' => 'supplier', 'entity_id' => (int)$existing_supplier['supplier_id'],
                    'description'   => 'Updated by supplier import',
                ]);
                $results['successful']++;
            } else {
                $results['skipped']++;
            }
        } else {
            // Insert new supplier
            if ($import_action === 'add_new' || $import_action === 'add_update') {
                // Same as Add Supplier: the company-format code (security.md §18) is
                // allocated in the insert's transaction, so a failed row burns no number,
                // and the supplier gets its own payables sub-account.
                $pdo->beginTransaction();
                $supplier_code = nextCode($pdo, 'SUP');
                $insert_stmt->execute([
                    $supplier_name, $company_name, $contact_person, $contact_title,
                    $email, $phone, $mobile, $fax, $website, $address, $city, $state,
                    $country, $postal_code, $tax_id, $vat_number, $payment_terms,
                    $currency, $bank_name, $bank_account, $bank_address, $description,
                    $status, $supplier_code, $_SESSION['user_id']
                ]);
                $new_supplier_id = (int)$pdo->lastInsertId();
                ensureActorLedgerAccount($pdo, 'supplier', $new_supplier_id, $supplier_name);
                $pdo->commit();
                logAudit($pdo, $_SESSION['user_id'], 'create_supplier', [
                    'activity_type' => 'supplier', 'entity_type' => 'supplier', 'entity_id' => $new_supplier_id,
                    'description'   => "Created supplier $supplier_name ($supplier_code) by import",
                ]);
                $results['successful']++;
            } else {
                $results['skipped']++;
            }
        }
        
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $error = strtr(t('Row {0}: Database error - {1}'), ['{0}' => $row_number, '{1}' => $e->getMessage()]);
        $results['errors'][] = $error;
        $results['failed']++;
        
        if (!$skip_errors) {
            break;
        }
    }
}

fclose($handle);

$log_details = "Imported suppliers: " . $results['successful'] . " successful, " .
               $results['failed'] . " failed, " . $results['skipped'] . " skipped";
logActivity($pdo, $_SESSION['user_id'], "Imported Suppliers", $log_details);

header('Content-Type: application/json');
echo json_encode([
    'success' => true,
    'message' => t('Import completed successfully'),
    'results' => $results
]);