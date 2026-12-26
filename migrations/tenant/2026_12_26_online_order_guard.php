<?php
/**
 * migrations/tenant/2026_12_26_online_order_guard.php
 *
 * Limits per phone number and connection, and blocked numbers, for the retail online shop.
 * Body: core/online_order_guard_schema.php. Additive and idempotent.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../../core/tenant_migration_bootstrap.php';
require_once __DIR__ . '/../../core/online_order_guard_schema.php';
global $pdo;

echo "Starting migration: online order guard (tenant)...\n";

try {
    onlineOrderGuardEnsureSchema($pdo, function (string $m) { echo $m . "\n"; });
    echo "Migration complete.\n";
} catch (PDOException $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
