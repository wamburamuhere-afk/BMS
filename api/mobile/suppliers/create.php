<?php
// scope-audit: skip — no project/warehouse scope on supplier creation
header('Content-Type: application/json');
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/mobile_auth.php';
require_once __DIR__ . '/../../../core/code_generator.php';
mobileBearerAuth();

if (!isAuthenticated()) { http_response_code(401); echo json_encode(['success'=>false,'message'=>'Unauthorized']); exit; }
if (!canCreate('suppliers')) { http_response_code(403); echo json_encode(['success'=>false,'message'=>t('Permission denied')]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success'=>false,'message'=>t('Method not allowed')]); exit; }
if (empty($_SERVER['HTTP_AUTHORIZATION'])) csrf_check();

$body = $_POST;
if (empty($body)) { $raw = file_get_contents('php://input'); if ($raw) { $body = json_decode($raw, true) ?: []; } }

// Check if the idempotency column is available (migration may not have run on this tenant yet).
$hasClientUuid = false;
try {
    $r = $pdo->query("SHOW COLUMNS FROM suppliers LIKE 'client_uuid'");
    $hasClientUuid = (bool)($r && $r->fetch());
} catch (PDOException $_) {}

// Parse idempotency key and do duplicate check only when column exists.
$client_uuid = '';
if ($hasClientUuid) {
    $rawUuid = trim($body['client_uuid'] ?? '');
    if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $rawUuid)) {
        $client_uuid = $rawUuid;
    }
    if ($client_uuid !== '') {
        try {
            $dupChk = $pdo->prepare("SELECT supplier_id, supplier_code, supplier_name FROM suppliers WHERE client_uuid = ? LIMIT 1");
            $dupChk->execute([$client_uuid]);
            if ($dup = $dupChk->fetch(PDO::FETCH_ASSOC)) {
                echo json_encode(['success' => true, 'idempotent' => true, 'supplier_id' => (int)$dup['supplier_id'], 'supplier_code' => $dup['supplier_code'], 'supplier_name' => $dup['supplier_name'], 'message' => t('Supplier already exists.')]);
                exit;
            }
        } catch (PDOException $_idemp) { $client_uuid = ''; }
    }
}

$supplier_name = trim($body['supplier_name'] ?? '');
if ($supplier_name === '') { http_response_code(422); echo json_encode(['success'=>false,'message'=>t('Supplier name is required')]); exit; }
if (mb_strlen($supplier_name) > 191) { http_response_code(422); echo json_encode(['success'=>false,'message'=>t('Supplier name too long (max 191 characters)')]); exit; }

$contact_person  = trim($body['contact_person']  ?? '');
$phone           = trim($body['phone']           ?? '');
$email           = trim($body['email']           ?? '');
$address         = trim($body['address']         ?? '');
$city            = trim($body['city']            ?? '');
$supplier_type   = trim($body['supplier_type']   ?? '');
$notes           = trim($body['notes']           ?? '');
$_st             = $body['status'] ?? 'active';
$status          = in_array($_st, ['active','inactive'], true) ? $_st : 'active';

try {
    $supplier_code = nextCode($pdo, 'SUP');

    // Full INSERT — includes optional columns added by the 2026_09_30 migration.
    // Falls back to core-only columns on "Unknown column" for tenants where the
    // migration has not yet run (e.g. supplier.notes absent from older schemas).
    $doInsert = function (bool $withUuid) use ($pdo, $client_uuid, $supplier_code, $supplier_name,
        $contact_person, $phone, $email, $address, $city, $supplier_type, $notes, $status): void {

        $cols   = $withUuid
            ? "(client_uuid, supplier_code, supplier_name, contact_person, phone, email, address, city, supplier_type, notes, status, created_at, created_by)"
            : "(supplier_code, supplier_name, contact_person, phone, email, address, city, supplier_type, notes, status, created_at, created_by)";
        $ph     = $withUuid ? "?,?,?,?,?,?,?,?,?,?,?,NOW(),?" : "?,?,?,?,?,?,?,?,?,?,NOW(),?";
        $params = $withUuid
            ? [$client_uuid ?: null, $supplier_code, $supplier_name,
               $contact_person !== '' ? $contact_person : null,
               $phone !== '' ? $phone : null, $email !== '' ? $email : null,
               $address !== '' ? $address : null, $city !== '' ? $city : null,
               $supplier_type !== '' ? $supplier_type : null, $notes !== '' ? $notes : null,
               $status, $_SESSION['user_id']]
            : [$supplier_code, $supplier_name,
               $contact_person !== '' ? $contact_person : null,
               $phone !== '' ? $phone : null, $email !== '' ? $email : null,
               $address !== '' ? $address : null, $city !== '' ? $city : null,
               $supplier_type !== '' ? $supplier_type : null, $notes !== '' ? $notes : null,
               $status, $_SESSION['user_id']];

        try {
            $pdo->prepare("INSERT INTO suppliers $cols VALUES ($ph)")->execute($params);
        } catch (PDOException $e) {
            if (stripos($e->getMessage(), 'Unknown column') === false) throw $e;
            // Older tenant schema missing optional columns — retry with guaranteed core columns only.
            error_log('mobile/suppliers/create.php schema fallback (run tenant migration 2026_09_30): ' . $e->getMessage());
            $coreParams = $withUuid
                ? [$client_uuid ?: null, $supplier_code, $supplier_name,
                   $phone !== '' ? $phone : null, $email !== '' ? $email : null,
                   $address !== '' ? $address : null, $status, $_SESSION['user_id']]
                : [$supplier_code, $supplier_name,
                   $phone !== '' ? $phone : null, $email !== '' ? $email : null,
                   $address !== '' ? $address : null, $status, $_SESSION['user_id']];
            $coreCols = $withUuid
                ? "(client_uuid, supplier_code, supplier_name, phone, email, address, status, created_at, created_by)"
                : "(supplier_code, supplier_name, phone, email, address, status, created_at, created_by)";
            $corePh = $withUuid ? "?,?,?,?,?,?,?,NOW(),?" : "?,?,?,?,?,?,NOW(),?";
            $pdo->prepare("INSERT INTO suppliers $coreCols VALUES ($corePh)")->execute($coreParams);
        }
    };
    $doInsert($hasClientUuid);
    $supplier_id = (int)$pdo->lastInsertId();

    logActivity($pdo, $_SESSION['user_id'], "Mobile: created supplier $supplier_name ($supplier_code)");
    logAudit($pdo, $_SESSION['user_id'], 'create_supplier', [
        'activity_type' => 'supplier', 'entity_type' => 'supplier', 'entity_id' => $supplier_id,
        'description'   => "Created supplier $supplier_name ($supplier_code) from mobile",
        'new_values'    => ['supplier_name' => $supplier_name, 'supplier_code' => $supplier_code],
    ]);

    echo json_encode([
        'success'       => true,
        'supplier_id'   => $supplier_id,
        'supplier_code' => $supplier_code,
        'supplier_name' => $supplier_name,
        'message'       => t('Supplier created successfully'),
    ]);
} catch (Throwable $e) {
    error_log('mobile/suppliers/create.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success'=>false,'message'=>t('Server error')]);
}
