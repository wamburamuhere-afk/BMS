<?php
/**
 * migrations/2026_12_02_remove_mm_leftover_accounts_legacy_db.php
 * Legacy-DB mirror of migrations/tenant/2026_12_02_remove_mm_leftover_accounts.php.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/mm_account_cleanup.php';
global $pdo;

echo "Starting legacy migration: remove_mm_leftover_accounts...\n";
try {
    $r = mmRemoveLeftoverAccounts($pdo);
    echo "  - deleted: {$r['deleted']}, set inactive: {$r['deactivated']}, settings removed: {$r['settings']}\n";
    echo "Migration complete: remove_mm_leftover_accounts.\n";
} catch (PDOException $e) {
    echo "Migration FAILED: " . $e->getMessage() . "\n";
    exit(1);
}
