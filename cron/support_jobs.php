<?php
/**
 * cron/support_jobs.php — support reminders, email retries and auto-close, without waiting
 * for someone to open BMS (nights, weekends). Same work as api/run_background_jobs.php does,
 * with the same 10-minute limit, so running both never sends anything twice.
 *
 * crontab:  0-59/10 * * * *  php /var/www/<host>/public_html/cron/support_jobs.php >/dev/null 2>&1
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/support_notify.php';

echo supportRunJobs() ? "Support jobs ran.\n" : "Not due yet.\n";
