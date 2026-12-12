<?php
/**
 * migrations/tenant/2026_12_12_company_profile_print.php
 * Printed Company Profile: the key-staff list (company_profile_key_staff).
 * The extra profile text/lists live in system_settings and need no schema.
 * Additive + idempotent.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../../core/tenant_migration_bootstrap.php';
global $pdo;

echo "Starting tenant migration: company_profile_print...\n";

try {
    require_once __DIR__ . '/../../core/company_profile_print.php';
    cppEnsureSchema($pdo, function (string $m) { echo $m . "\n"; });
    echo "Migration complete: company_profile_print.\n";
} catch (PDOException $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
