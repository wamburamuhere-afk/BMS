<?php
require_once __DIR__ . '/../../roots.php';

header('Content-Type: application/json');

if (!isAuthenticated()) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

// canEdit('payroll') admin-bypasses internally; replaces legacy hard-coded
// role-string check so future non-admin roles can be delegated via user_roles.php.
if (!canEdit('payroll')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => t('Permission denied: you do not have permission to update payroll settings')]);
    exit;
}

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        throw new Exception(t('Invalid request method'));
    }
    
    $settings_json = $_POST['settings'] ?? '';
    if (empty($settings_json)) {
        throw new Exception(t('No settings provided'));
    }
    
    $settings = json_decode($settings_json, true);
    if (!is_array($settings)) {
        throw new Exception(t('Invalid settings format'));
    }
    
    $pdo->beginTransaction();
    
    $updated_count = 0;
    $user_id = $_SESSION['user_id'];
    
    foreach ($settings as $setting) {
        $key = $setting['key'] ?? '';
        $value = $setting['value'] ?? '';
        
        if (empty($key)) continue;
        
        // Update or insert setting
        $stmt = $pdo->prepare("
            INSERT INTO payroll_settings (setting_key, setting_value, updated_by) 
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                setting_value = VALUES(setting_value),
                updated_by = VALUES(updated_by),
                updated_at = CURRENT_TIMESTAMP
        ");
        
        $stmt->execute([$key, $value, $user_id]);
        $updated_count++;
    }
    
    $pdo->commit();

    logActivity($pdo, $user_id, "Updated Payroll Settings", "Settings updated: $updated_count");

    echo json_encode([
        'success' => true,
        'message' => strtr(t('{0} setting(s) updated successfully'), ['{0}' => $updated_count])
    ]);
    
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage()
    ]);
}
