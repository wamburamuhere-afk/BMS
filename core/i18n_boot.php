<?php
/**
 * i18n_boot.php — safety net for scripts that can run WITHOUT roots.php
 * (cron jobs, CLI tools, standalone/mobile endpoints, early core libraries).
 *
 * Makes t() / te() / tj() available. With no language loaded they simply
 * return the English text, so such scripts behave exactly as before. When
 * roots.php is loaded later (or earlier), require_once keeps a single copy of
 * core/i18n.php, so nothing is declared twice.
 */
if (!function_exists('t')) {
    if (!defined('ROOT_DIR')) {
        define('ROOT_DIR', dirname(__DIR__));
    }
    require_once ROOT_DIR . '/core/i18n.php';
}
