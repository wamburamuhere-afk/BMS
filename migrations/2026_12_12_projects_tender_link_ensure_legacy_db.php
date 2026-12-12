<?php
/**
 * migrations/2026_12_12_projects_tender_link_ensure_legacy_db.php
 *
 * Legacy-DB mirror of migrations/tenant/2026_12_12_projects_tender_link_ensure.php.
 * The main database already ran migrations/2026_09_05_tender_award_project_link.php,
 * so this is normally a no-op there; it is here so every tenant migration has a mirror.
 *
 * Tenant copy of migrations/2026_09_05_tender_award_project_link.php.
 *
 * That migration (projects.tender_id + uniq_project_tender, projects.budget_currency,
 * project_boq_bills, project_boq_items) lives in the main migrations/ folder, so it only
 * ever ran on the main database. Company databases created from the schema template
 * after 2026-09-08 have these; older company databases never got them. On those,
 * Company Profile print (core/company_profile_print.php cppProjects) fails with
 * "Unknown column 'p.budget_currency'" (seen 2026-12-12 on a demo company), and awarding
 * a tender (core/tender_award.php) cannot insert tender_id / budget_currency.
 *
 * Adds each piece only where missing. Idempotent; a no-op where everything exists.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../roots.php';
global $pdo;

echo "Starting legacy migration: ensure projects tender link columns and project BOQ tables...\n";

try {
    if (!(bool)$pdo->query("SHOW TABLES LIKE 'projects'")->fetch()) {
        echo "  No projects table on the legacy database — skipping.\n";
        echo "Migration complete.\n";
        exit(0);
    }

    if ($pdo->query("SHOW COLUMNS FROM projects LIKE 'budget_currency'")->fetch()) {
        echo "  projects.budget_currency already exists — skipping.\n";
    } else {
        $pdo->exec("ALTER TABLE projects ADD COLUMN budget_currency VARCHAR(3) NOT NULL DEFAULT 'TZS'");
        echo "  + Added projects.budget_currency (VARCHAR(3) NOT NULL DEFAULT 'TZS').\n";
    }

    if ($pdo->query("SHOW COLUMNS FROM projects LIKE 'tender_id'")->fetch()) {
        echo "  projects.tender_id already exists — skipping.\n";
    } else {
        $pdo->exec("ALTER TABLE projects ADD COLUMN tender_id INT NULL DEFAULT NULL");
        echo "  + Added projects.tender_id (INT NULL).\n";
    }

    if ($pdo->query("SHOW INDEX FROM projects WHERE Key_name = 'uniq_project_tender'")->fetch()) {
        echo "  Index uniq_project_tender already exists — skipping.\n";
    } else {
        // A tenant that already has tender_id with the same tender on two projects
        // cannot take the unique key; leave the data alone and say so instead of failing.
        $dupes = (int)$pdo->query("
            SELECT COUNT(*) FROM (
                SELECT tender_id FROM projects WHERE tender_id IS NOT NULL
                 GROUP BY tender_id HAVING COUNT(*) > 1
            ) d")->fetchColumn();
        if ($dupes > 0) {
            echo "  ! uniq_project_tender NOT added: $dupes tender(s) linked to more than one project. Fix the data, then re-run.\n";
        } else {
            $pdo->exec("ALTER TABLE projects ADD UNIQUE KEY uniq_project_tender (tender_id)");
            echo "  + Added unique key uniq_project_tender (tender_id).\n";
        }
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS project_boq_bills (
            bill_id INT NOT NULL AUTO_INCREMENT,
            project_id INT NOT NULL,
            bill_title VARCHAR(255) NOT NULL DEFAULT 'Bill No. 1 - General',
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (bill_id),
            KEY idx_pbb_project (project_id),
            CONSTRAINT fk_pbb_project FOREIGN KEY (project_id) REFERENCES projects(project_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "  project_boq_bills ready.\n";

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS project_boq_items (
            item_id INT NOT NULL AUTO_INCREMENT,
            bill_id INT NOT NULL,
            description TEXT NOT NULL,
            unit VARCHAR(50) DEFAULT NULL,
            qty DECIMAL(12,3) NOT NULL DEFAULT 0,
            rate DECIMAL(15,2) NOT NULL DEFAULT 0,
            amount DECIMAL(18,2) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (item_id),
            KEY idx_pbi_bill (bill_id),
            CONSTRAINT fk_pbi_bill FOREIGN KEY (bill_id) REFERENCES project_boq_bills(bill_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    echo "  project_boq_items ready.\n";

    echo "Migration complete.\n";
} catch (PDOException $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
