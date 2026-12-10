<?php
/**
 * migrations/2026_12_09_platform_sms_legacy_db.php
 * Legacy-DB mirror of migrations/tenant/2026_12_09_platform_sms.php.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../roots.php';
global $pdo;

if (!(bool)$pdo->query("SHOW TABLES LIKE 'system_settings'")->fetch()) {
    echo "Legacy DB has no system_settings table — skipping platform_sms migration.\n";
    exit(0);
}

echo "Starting legacy migration: platform_sms...\n";

try {
    require_once __DIR__ . '/../core/sms_schema.php';
    smsEnsureTenantSchema($pdo, function (string $m) { echo $m . "\n"; });
    echo "Migration complete: platform_sms (legacy).\n";
} catch (PDOException $e) {
    echo "Migration FAILED: " . $e->getMessage() . "\n";
    exit(1);
}
