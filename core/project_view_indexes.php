<?php
/**
 * core/project_view_indexes.php — project_id / budget_id indexes read by the
 * project details page (api/operations/get_project.php).
 *
 * Checked on the dev database (2026-12-13): expenses had no index on
 * project_id or budget_id; payment_vouchers, purchase_returns and suppliers
 * had none on project_id; budgets had project_id only as the 4th column of
 * unique_budget(category_id, budget_year, budget_month, project_id), which a
 * `WHERE project_id = ?` cannot use. Every one of those reads was a full table
 * scan, and the budgets list summed the whole expenses table once per budget.
 *
 * Pure ADD KEY, no data change. Safe to re-run: an index is skipped when ANY
 * existing index already starts with the column (not only when the name
 * matches), and when the table or column is missing on an older database.
 *
 * Used by migrations/2026_12_13_project_view_indexes_legacy_db.php (main database) and
 * migrations/tenant/2026_12_13_project_view_indexes.php (every tenant).
 */

if (!function_exists('bmsProjectViewIndexList')) {
    /** [table, key name, column] — one single-column index each. */
    function bmsProjectViewIndexList(): array
    {
        return [
            ['expenses',         'ix_exp_project',  'project_id'],
            ['expenses',         'ix_exp_budget',   'budget_id'],
            ['payment_vouchers', 'ix_pv_project',   'project_id'],
            ['budgets',          'ix_bud_project',  'project_id'],
            ['purchase_returns', 'ix_pret_project', 'project_id'],
            ['suppliers',        'ix_sup_project',  'project_id'],
        ];
    }
}

if (!function_exists('bmsEnsureProjectViewIndexes')) {
    /**
     * Add each missing index. Returns the number of indexes added.
     * $log receives one human-readable line per table/column.
     */
    function bmsEnsureProjectViewIndexes(PDO $pdo, ?callable $log = null): int
    {
        $log = $log ?: function (string $m) {};
        $added = 0;

        foreach (bmsProjectViewIndexList() as [$table, $keyName, $column]) {
            $tableOk = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table))->fetch();
            if (!$tableOk) {
                $log("  · $table does not exist on this database, skipping.");
                continue;
            }
            $colOk = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($column))->fetch();
            if (!$colOk) {
                $log("  · $table.$column does not exist on this database, skipping.");
                continue;
            }

            // Any index (whatever its name) whose FIRST column is $column
            // already serves `WHERE $column = ?` — adding another would only
            // duplicate it.
            $leading = $pdo->query(
                "SHOW INDEX FROM `$table` WHERE Column_name = " . $pdo->quote($column)
                . " AND Seq_in_index = 1"
            )->fetch(PDO::FETCH_ASSOC);
            if ($leading) {
                $log("  · $table.$column already indexed by {$leading['Key_name']}, skipping.");
                continue;
            }

            // A key of this name on other columns would make ADD KEY fail.
            $nameTaken = $pdo->query(
                "SHOW INDEX FROM `$table` WHERE Key_name = " . $pdo->quote($keyName)
            )->fetch();
            if ($nameTaken) {
                $log("  ! $table already has a key named $keyName on other columns, skipping.");
                continue;
            }

            $pdo->exec("ALTER TABLE `$table` ADD KEY `$keyName` (`$column`)");
            $log("  + added $table.$keyName on ($column).");
            $added++;
        }

        return $added;
    }
}
