<?php
/**
 * migrations/tenant/2026_12_02_remove_mm_leftover_accounts.php
 *
 * Mobile Money module removed (2026-10-13): take its 9 leftover GL accounts out of the
 * Chart of Accounts. Never-used accounts are deleted, used ones set inactive. Idempotent.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../../core/tenant_migration_bootstrap.php';
require_once __DIR__ . '/../../core/mm_account_cleanup.php';
global $pdo;

echo "Starting tenant migration: remove_mm_leftover_accounts...\n";
try {
    $r = mmRemoveLeftoverAccounts($pdo);
    echo "  - deleted: {$r['deleted']}, set inactive: {$r['deactivated']}, settings removed: {$r['settings']}\n";
    echo "Migration complete: remove_mm_leftover_accounts.\n";
} catch (PDOException $e) {
    echo "Migration FAILED: " . $e->getMessage() . "\n";
    exit(1);
}
