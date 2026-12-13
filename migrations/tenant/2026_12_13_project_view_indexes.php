<?php
/**
 * migrations/tenant/2026_12_13_project_view_indexes.php
 * Project details page — missing project_id / budget_id indexes on expenses,
 * payment_vouchers, budgets, purchase_returns and suppliers. Pure ADD KEY,
 * guarded so it is safe to re-run (core/project_view_indexes.php).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../../core/tenant_migration_bootstrap.php';
require_once __DIR__ . '/../../core/project_view_indexes.php';
global $pdo;

echo "Starting tenant migration: project_view_indexes...\n";

try {
    bmsEnsureProjectViewIndexes($pdo, function (string $m) { echo $m . "\n"; });
    echo "Migration complete: project_view_indexes.\n";
} catch (PDOException $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
