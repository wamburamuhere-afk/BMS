<?php
// scope-audit: skip — warehouse creation; admin or canCreate('warehouses') only
header('Content-Type: application/json');
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../core/mobile_auth.php';
mobileBearerAuth();

if (!isAuthenticated()) { http_response_code(401); echo json_encode(['success'=>false,'message'=>'Unauthorized']); exit; }
if (!canCreate('warehouses')) { http_response_code(403); echo json_encode(['success'=>false,'message'=>t('Permission denied')]); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo json_encode(['success'=>false,'message'=>t('Method not allowed')]); exit; }
if (empty($_SERVER['HTTP_AUTHORIZATION'])) csrf_check();

$body = $_POST;
if (empty($body)) { $raw = file_get_contents('php://input'); if ($raw) { $body = json_decode($raw, true) ?: []; } }

// Self-heal DDL (outside any transaction — MySQL DDL causes implicit commit).
try {
    if (!$pdo->query("SHOW COLUMNS FROM warehouses LIKE 'client_uuid'")->fetch()) {
        $pdo->exec("ALTER TABLE warehouses ADD COLUMN client_uuid VARCHAR(36) NULL");
        try { $pdo->exec("ALTER TABLE warehouses ADD UNIQUE KEY ux_warehouses_client_uuid (client_uuid)"); } catch (PDOException $_ddlE) {}
    }
} catch (PDOException $_ddlE) {}

// Parse idempotency key.
$client_uuid = '';
$rawUuid = trim($body['client_uuid'] ?? '');
if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $rawUuid)) {
    $client_uuid = $rawUuid;
}

// Idempotency pre-check.
if ($client_uuid !== '') {
    try {
        $dupChk = $pdo->prepare("SELECT warehouse_id, warehouse_code, warehouse_name FROM warehouses WHERE client_uuid = ? LIMIT 1");
        $dupChk->execute([$client_uuid]);
        if ($dup = $dupChk->fetch(PDO::FETCH_ASSOC)) {
            echo json_encode(['success' => true, 'idempotent' => true, 'warehouse_id' => (int)$dup['warehouse_id'], 'warehouse_code' => $dup['warehouse_code'], 'warehouse_name' => $dup['warehouse_name'], 'message' => t('Shop already exists.')]);
            exit;
        }
    } catch (PDOException $_idemp) { $client_uuid = ''; }
}

$warehouse_name = trim($body['warehouse_name'] ?? '');
if ($warehouse_name === '') { http_response_code(422); echo json_encode(['success'=>false,'message'=>t('Shop name is required')]); exit; }

$warehouse_code = strtoupper(trim($body['warehouse_code'] ?? ''));
$address        = trim($body['address']  ?? '');
$city           = trim($body['city']     ?? '');
$phone          = trim($body['phone']    ?? '');
$email          = trim($body['email']    ?? '');
$contact_person = trim($body['contact_person'] ?? '');
$notes          = trim($body['notes']    ?? '');
$_pm            = $body['pos_mode'] ?? 'retail';
$pos_mode       = in_array($_pm, ['retail','restaurant','hybrid'], true) ? $_pm : 'retail';
// Restaurant POS off, or not Smart POS → a new shop is always retail.
require_once __DIR__ . '/../../../core/pos_nav.php';
if (!posModeSelectable()) {
    $pos_mode = 'retail';
}
$_st            = $body['status'] ?? 'active';
$status         = in_array($_st, ['active','inactive','maintenance'], true) ? $_st : 'active';

// The plan's shop limit (+ extra shops bought) — service_plans_plan.md Phase 5.
if ($status === 'active' && function_exists('tenantCanActivateShop') && !tenantCanActivateShop($pdo)) {
    http_response_code(422);
    echo json_encode(['success'=>false,'message'=>tenantShopLimitMessage(),'code'=>'shop_limit_reached']);
    exit;
}

require_once __DIR__ . '/../../../core/code_generator.php';

try {
    $user_id = (int)$_SESSION['user_id'];
    // warehouse_code has a UNIQUE key across all statuses (incl. deleted), so check without a status filter.
    $dup = $pdo->prepare("SELECT 1 FROM warehouses WHERE warehouse_code = ?");

    if ($warehouse_code !== '') {
        $dup->execute([$warehouse_code]);
        if ($dup->fetchColumn()) {
            http_response_code(409);
            echo json_encode(['success'=>false,'message'=>strtr(t('Shop code \'{0}\' is already in use'), ['{0}' => $warehouse_code])]);
            exit;
        }
    }

    $pdo->beginTransaction();

    if ($warehouse_code === '') {
        // Sequential company code; skip any number already taken by a manually-typed code.
        for ($i = 0; $i < 50; $i++) {
            $warehouse_code = nextCode($pdo, 'WH');
            $dup->execute([$warehouse_code]);
            if (!$dup->fetchColumn()) break;
        }
    }

    $stmt = $pdo->prepare("
        INSERT INTO warehouses
            (client_uuid, warehouse_name, warehouse_code, address, city, phone, email,
             contact_person, pos_mode, status, notes, capacity, is_primary, created_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, NOW())
    ");
    $stmt->execute([
        $client_uuid ?: null,
        $warehouse_name, $warehouse_code,
        $address        !== '' ? $address        : null,
        $city           !== '' ? $city           : null,
        $phone          !== '' ? $phone          : null,
        $email          !== '' ? $email          : null,
        $contact_person !== '' ? $contact_person : null,
        $pos_mode, $status,
        $notes          !== '' ? $notes          : null,
        $user_id,
    ]);
    $warehouse_id = (int)$pdo->lastInsertId();

    // Every warehouse needs at least one location (required by stock ledger)
    $pdo->prepare("
        INSERT INTO locations (warehouse_id, location_name, location_code, location_type, capacity, status, created_by)
        VALUES (?, 'Main Storage Area', 'MAIN', 'storage', 0, 'active', ?)
    ")->execute([$warehouse_id, $user_id]);

    // Grant creator access to their new warehouse (matches web behaviour)
    if (!isAdmin()) {
        if (!isset($_SESSION['scope'])) loadUserScope($user_id);
        $scope = $_SESSION['scope'] ?? [];
        if (empty($scope['is_admin'])) {
            $granted = $scope['warehouses'] ?? [];
            if (!in_array('*', $granted, true) && !in_array($warehouse_id, $granted, true)) {
                try {
                    $pdo->prepare("INSERT IGNORE INTO user_scope_overrides (user_id, resource_type, resource_id, granted_by, created_at) VALUES (?, 'warehouse', ?, ?, NOW())")
                        ->execute([$user_id, $warehouse_id, $user_id]);
                    $_SESSION['scope']['warehouses'][] = $warehouse_id;
                } catch (Throwable $e) {
                    // Non-fatal — creator can still see it after next login
                }
            }
        }
    }

    $pdo->commit();

    logActivity($pdo, $user_id, "Mobile: created shop '$warehouse_name' ($warehouse_code)");
    // A Smart POS shop in Restaurant/Hybrid mode: the ready-made restaurant roles are there by default.
    require_once __DIR__ . '/../../../core/restaurant_ready_roles.php';
    restaurantReadyRolesSync($pdo, true);

    echo json_encode([
        'success'        => true,
        'warehouse_id'   => $warehouse_id,
        'warehouse_code' => $warehouse_code,
        'warehouse_name' => $warehouse_name,
        'message'        => t('Shop created successfully'),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('mobile/warehouses/create.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success'=>false,'message'=>t('Server error')]);
}
