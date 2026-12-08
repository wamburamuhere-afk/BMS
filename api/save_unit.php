<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../roots.php';

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if (!canCreate('products')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Access Denied: you do not have permission to add product units')]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $unit_name = trim($_POST['unit_name']);
    $unit_code = trim($_POST['unit_code']);
    
    if (empty($unit_name) || empty($unit_code)) {
        echo json_encode(['success' => false, 'message' => t('Both name and code are required')]);
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("INSERT INTO product_units (unit_code, unit_name) VALUES (?, ?)");
        $stmt->execute([$unit_code, $unit_name]);

        logActivity($pdo, $_SESSION['user_id'], "Created Product Unit", "Unit: $unit_name (Code: $unit_code)");

        echo json_encode([
            'success' => true,
            'message' => t('Unit added successfully'),
            'unit' => ['unit_code' => $unit_code, 'unit_name' => $unit_name]
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() == 23000) {
            echo json_encode(['success' => false, 'message' => t('Unit code already exists')]);
        } else {
            echo json_encode(['success' => false, 'message' => strtr(t('Error: {0}'), ['{0}' => $e->getMessage()])]);
        }
    }
}
?>
