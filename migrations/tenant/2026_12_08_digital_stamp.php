<?php
/**
 * migrations/tenant/2026_12_08_digital_stamp.php
 *
 * Digital Stamp (digital_stamp_plan.md): tables, the three rights and the
 * "Document stamped" notification event. The page itself follows the
 * E-Signature module switch (core/feature_registry.php). Idempotent.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../../core/tenant_migration_bootstrap.php';
global $pdo;

echo "Starting tenant migration: digital_stamp...\n";

try {
    require_once __DIR__ . '/../../core/digital_stamp_schema.php';
    dstEnsureSchema($pdo, function (string $m) { echo $m . "\n"; });
    echo "Migration complete: digital_stamp.\n";
} catch (PDOException $e) {
    echo "Migration FAILED: " . $e->getMessage() . "\n";
    exit(1);
}
