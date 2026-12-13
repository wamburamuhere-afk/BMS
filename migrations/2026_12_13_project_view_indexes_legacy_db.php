<?php
/**
 * migrations/2026_12_13_project_view_indexes_legacy_db.php
 * Main-database mirror of migrations/tenant/2026_12_13_project_view_indexes.php.
 * Additive + idempotent.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/project_view_indexes.php';
global $pdo;

/**
 * Project details page — missing project_id / budget_id indexes on expenses,
 * payment_vouchers, budgets, purchase_returns and suppliers. See
 * core/project_view_indexes.php for the measurements and the duplicate guard.
 * Same change ships for every tenant in
 * migrations/tenant/2026_12_13_project_view_indexes.php.
 */

echo "Starting migration: project view indexes (main database)...\n";

try {
    bmsEnsureProjectViewIndexes($pdo, function (string $m) { echo $m . "\n"; });
    echo "Migration complete.\n";
} catch (PDOException $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
