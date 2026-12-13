<?php
/**
 * migrations/tenant/2026_12_13_login_precise_area.php
 * Login History: the region + district of a device-reported position
 * (user_sessions.precise_country / precise_region / precise_district), named
 * from the local boundaries file, and filled in for positions already saved.
 * Additive + idempotent.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../../core/tenant_migration_bootstrap.php';
global $pdo;

echo "Starting tenant migration: login_precise_area...\n";

try {
    require_once __DIR__ . '/../../core/geo_area.php';
    $log = function (string $m) { echo $m . "\n"; };
    geoAreaEnsureColumns($pdo, $log);
    $cols = $pdo->query("SHOW COLUMNS FROM user_sessions")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('precise_country', $cols, true)) geoAreaBackfill($pdo, $log);
    echo "Migration complete: login_precise_area.\n";
} catch (PDOException $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
