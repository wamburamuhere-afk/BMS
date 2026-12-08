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
    // Standalone scripts (e.g. the superadmin panel) do not run roots.php, so pick the
    // language up here: session value if a session is already open, else the language cookie;
    // t() resolves it lazily once a session becomes active (see core/i18n.php).
    $GLOBALS['__i18n_lazy'] = true;
    $__bmsLang = $_SESSION['user_lang'] ?? ($_COOKIE['bms_lang'] ?? null);
    if (is_string($__bmsLang) && $__bmsLang !== '') { loadLanguage($__bmsLang); }
    unset($__bmsLang);
}
