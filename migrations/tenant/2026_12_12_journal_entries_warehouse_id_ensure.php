<?php
/**
 * migrations/tenant/2026_12_12_journal_entries_warehouse_id_ensure.php
 *
 * Safety net: core/ledger_post.php's postLedgerEntry() has written
 * journal_entries.warehouse_id since 2026-09-10, so on any database where that
 * column is missing EVERY ledger posting fails with "Unknown column 'warehouse_id'"
 * (seen on 2026-12-12 on a demo company's Record Payment). The 2026-09-11/12
 * migrations add it, but a tenant that skipped them, or was restored from an older
 * dump, has them marked done and never gets it. This one checks again and adds the
 * column and its index only where missing. Idempotent; a no-op where it exists.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../../core/tenant_migration_bootstrap.php';
global $pdo;   // connected to the ONE tenant this run is processing

echo "Starting tenant migration: ensure journal_entries.warehouse_id exists...\n";

try {
    $has = $pdo->query("SHOW COLUMNS FROM journal_entries LIKE 'warehouse_id'")->fetch();
    if ($has) {
        echo "  journal_entries.warehouse_id already exists — skipping column add.\n";
    } else {
        $pdo->exec("ALTER TABLE journal_entries ADD COLUMN warehouse_id INT NULL AFTER project_id");
        echo "  + Added journal_entries.warehouse_id (INT NULL).\n";
    }

    $hasIdx = $pdo->query("SHOW INDEX FROM journal_entries WHERE Key_name = 'ix_je_warehouse'")->fetch();
    if ($hasIdx) {
        echo "  Index ix_je_warehouse already exists — skipping.\n";
    } else {
        $pdo->exec("ALTER TABLE journal_entries ADD INDEX ix_je_warehouse (warehouse_id)");
        echo "  + Added index ix_je_warehouse.\n";
    }

    echo "Migration complete.\n";
} catch (PDOException $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
