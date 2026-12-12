<?php
/**
 * migrations/2026_12_12_company_profile_print_legacy_db.php
 * Legacy-DB mirror of migrations/tenant/2026_12_12_company_profile_print.php.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../roots.php';
global $pdo;

if (!(bool)$pdo->query("SHOW TABLES LIKE 'employees'")->fetch()) {
    echo "Legacy DB has no employees table — skipping company_profile_print migration.\n";
    exit(0);
}

echo "Starting legacy migration: company_profile_print...\n";

try {
    require_once __DIR__ . '/../core/company_profile_print.php';
    cppEnsureSchema($pdo, function (string $m) { echo $m . "\n"; });
    echo "Migration complete: company_profile_print (legacy).\n";
} catch (PDOException $e) {
    echo "Migration FAILED: " . $e->getMessage() . "\n";
    exit(1);
}
