<?php
require_once __DIR__ . '/../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * actions/superadmin_plans.php — create/update/retire a plan. Control
 * database only. Guard order mirrors every other superadmin action: host,
 * session, POST, CSRF.
 */
require_once __DIR__ . '/../core/tenant_admin.php';
require_once __DIR__ . '/../core/plans.php';
require_once __DIR__ . '/../helpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

assertSuperadminHost();
superadminSessionReady();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => t('Method not allowed.')]);
    exit;
}

if (currentSuperadmin() === null) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => t('Your session has ended. Please sign in again.')]);
    exit;
}

csrf_check();

$action = (string)($_POST['action'] ?? '');

/** '' or non-numeric -> null (unlimited); otherwise the int. Same rule as superadmin_tenant_quotas.php. */
$toLimit = function (string $raw): ?int {
    $raw = trim($raw);
    return ($raw !== '' && ctype_digit($raw)) ? (int)$raw : null;
};

if ($action === 'create' || $action === 'update') {
    $in = [
        'name'           => (string)($_POST['name'] ?? ''),
        'description'    => (string)($_POST['description'] ?? ''),
        'max_users'      => $toLimit((string)($_POST['max_users'] ?? '')),
        'max_storage_mb' => $toLimit((string)($_POST['max_storage_mb'] ?? '')),
        'sort_order'     => (int)($_POST['sort_order'] ?? 0),
        'feature_keys'   => array_map('strval', (array)($_POST['feature_keys'] ?? [])),
    ];
    // The service-plan part of the form (service_plans_plan.md Phase 1). The
    // `catalog` marker matters: jQuery drops an empty array from the POST, so
    // "every price removed" must still reach createPlan()/updatePlan() as [].
    // Every value is re-validated there; nothing here is trusted.
    if ((string)($_POST['catalog'] ?? '') === '1') {
        $in += [
            'product_key' => (string)($_POST['product_key'] ?? ''),
            'tagline'     => (string)($_POST['tagline'] ?? ''),
            'max_shops'   => $toLimit((string)($_POST['max_shops'] ?? '')),
            'tier_rank'   => (int)($_POST['tier_rank'] ?? 0),
            'is_public'   => (string)($_POST['is_public'] ?? '') === '1',
            'is_popular'  => (string)($_POST['is_popular'] ?? '') === '1',
            'prices'      => array_values(array_filter((array)($_POST['prices'] ?? []), 'is_array')),
            'items'       => array_values(array_filter((array)($_POST['items'] ?? []), 'is_array')),
            'addons'      => array_values(array_filter((array)($_POST['addons'] ?? []), 'is_array')),
        ];
    }

    if ($action === 'create') {
        $r = createPlan($in);
    } else {
        $id = (int)($_POST['id'] ?? 0);
        if ($id <= 0) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => t('No plan specified.')]);
            exit;
        }
        $r = updatePlan($id, $in);
    }

    if (!$r['ok']) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => $r['error']]);
        exit;
    }
    echo json_encode(['success' => true, 'message' => $action === 'create' ? t('Plan created.') : t('Plan updated.')]);
    exit;
}

if ($action === 'save_product') {
    $r = updatePlatformProduct((string)($_POST['product_key'] ?? ''), [
        'name'                 => (string)($_POST['name'] ?? ''),
        'description'          => (string)($_POST['description'] ?? ''),
        'sort_order'           => (int)($_POST['sort_order'] ?? 0),
        'show_on_registration' => (string)($_POST['show_on_registration'] ?? '') === '1',
        'is_active'            => (string)($_POST['is_active'] ?? '') === '1',
    ]);
    if (!$r['ok']) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => $r['error']]);
        exit;
    }
    echo json_encode(['success' => true, 'message' => t('Product saved.')]);
    exit;
}

if ($action === 'toggle_active') {
    $id     = (int)($_POST['id'] ?? 0);
    $active = (string)($_POST['active'] ?? '') === '1';
    if ($id <= 0) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => t('No plan specified.')]);
        exit;
    }
    $r = setPlanActive($id, $active);
    if (!$r['ok']) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => $r['error']]);
        exit;
    }
    echo json_encode(['success' => true, 'message' => $active ? t('Plan restored.') : t('Plan retired.')]);
    exit;
}

http_response_code(422);
echo json_encode(['success' => false, 'message' => t('Unknown action.')]);
