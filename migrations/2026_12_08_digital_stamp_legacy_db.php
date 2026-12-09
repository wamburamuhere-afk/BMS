<?php
/**
 * migrations/2026_12_08_digital_stamp_legacy_db.php
 * Legacy-DB mirror of migrations/tenant/2026_12_08_digital_stamp.php.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../roots.php';
global $pdo;

if (!(bool)$pdo->query("SHOW TABLES LIKE 'permissions'")->fetch()) {
    echo "Legacy DB has no permissions table — skipping digital_stamp migration.\n";
    exit(0);
}

echo "Starting legacy migration: digital_stamp...\n";

try {
    require_once __DIR__ . '/../core/digital_stamp_schema.php';
    dstEnsureSchema($pdo, function (string $m) { echo $m . "\n"; });
    echo "Migration complete: digital_stamp (legacy).\n";
} catch (PDOException $e) {
    echo "Migration FAILED: " . $e->getMessage() . "\n";
    exit(1);
}
