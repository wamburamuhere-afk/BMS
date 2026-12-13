<?php
/**
 * migrations/2026_12_13_login_precise_area_legacy_db.php
 * Main-database mirror of migrations/tenant/2026_12_13_login_precise_area.php.
 * Additive + idempotent.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../roots.php';
global $pdo;

echo "Starting migration: login_precise_area (main database)...\n";

try {
    require_once __DIR__ . '/../core/geo_area.php';
    $log = function (string $m) { echo $m . "\n"; };
    geoAreaEnsureColumns($pdo, $log);
    $cols = $pdo->query("SHOW TABLES LIKE 'user_sessions'")->fetch()
        ? $pdo->query("SHOW COLUMNS FROM user_sessions")->fetchAll(PDO::FETCH_COLUMN) : [];
    if (in_array('precise_country', $cols, true)) geoAreaBackfill($pdo, $log);
    echo "Migration complete.\n";
} catch (PDOException $e) {
    echo "Migration failed: " . $e->getMessage() . "\n";
    exit(1);
}
