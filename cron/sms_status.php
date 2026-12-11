<?php
/**
 * cron/sms_status.php — the platform SMS account's status job (sms_plan.md phase 8). CLI only, once for the whole
 * server (the control registry holds every company's messages; not per company).
 *
 *   php cron/sms_status.php
 *
 * Every 5 minutes:
 *   - settles sends with no clear answer, or left holding by a stopped process, by asking NextSMS's logs by reference
 *     (charged if NextSMS sent it, released if not; never resent);
 *   - asks NextSMS whether recently sent messages were delivered, by messageId, for 48 hours.
 * Once a day: reconciliation with NextSMS's balance, and the stock check (unreadable / BMS allocation not covered /
 * low free stock in the BMS allocation).
 * Each company's own Messages tab catches up on its next SMS worker run (core/sms_delivery.php smsOutboxSyncFromWallet).
 * Does nothing (exit 0) when the platform SMS account is not set up on this server.
 *
 * crontab:  0-59/5 * * * *  php /var/www/<host>/public_html/cron/sms_status.php >/dev/null 2>&1
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/control_db.php';
require_once __DIR__ . '/../core/sms_delivery.php';

$started = microtime(true);
if (!controlDbReady() || !smsPlatformConfigured()) {
    printf("[%s] platform SMS not set up here - nothing to do\n", date('Y-m-d H:i'));
    exit(0);
}
$s = smsSettleOutstanding();
$d = smsDeliveryCheck();
printf("[%s] settled: %d checked, %d charged, %d released, %d waiting; delivery: %d checked, %d delivered, %d undelivered, %d pending%s - %.1fs\n",
       date('Y-m-d H:i'), $s['checked'], $s['charged'], $s['released'], $s['waiting'],
       $d['checked'], $d['delivered'], $d['undelivered'], $d['pending'],
       ($s['error'] || $d['error']) ? ' (' . trim(($s['error'] ?? '') . ' ' . ($d['error'] ?? '')) . ')' : '', microtime(true) - $started);
$r = smsReconcile();
if ($r['done']) echo "reconciliation: {$r['message']}\n";
$k = smsStockCheck();
if ($k['state'] !== 'skipped') echo "stock: {$k['state']}" . ($k['free'] !== null ? " ({$k['free']} free)" : '') . "\n";
exit(($s['error'] || $d['error']) ? 1 : 0);
