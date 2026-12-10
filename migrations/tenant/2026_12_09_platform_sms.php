<?php
/**
 * migrations/tenant/2026_12_09_platform_sms.php
 *
 * Platform SMS (sms_plan.md section D): the company's SMS queue/log and the
 * company-side columns SMS needs. The money side lives in the control database
 * (scripts/setup_control_db.php). Idempotent.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../../core/tenant_migration_bootstrap.php';
global $pdo;

echo "Starting tenant migration: platform_sms...\n";

try {
    require_once __DIR__ . '/../../core/sms_schema.php';
    smsEnsureTenantSchema($pdo, function (string $m) { echo $m . "\n"; });
    echo "Migration complete: platform_sms.\n";
} catch (PDOException $e) {
    echo "Migration FAILED: " . $e->getMessage() . "\n";
    exit(1);
}
