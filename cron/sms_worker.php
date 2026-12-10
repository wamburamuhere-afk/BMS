<?php
/**
 * cron/sms_worker.php — sends every company's queued SMS (sms_plan.md phase 0) and, once an hour, queues the
 * scheduled customer messages a company switched on (credit reminders, overdue invoices; phase 6).
 *
 * One crontab line serves the main database and every company:
 *     * * * * * php /var/www/<host>/public_html/cron/sms_worker.php >/dev/null 2>&1
 *
 * The run drains its own database, then starts itself once per company (status active or
 * trial) with BMS_TENANT_ID=<id> (core/sms_jobs.php). By hand:
 *     php cron/sms_worker.php                    # main database + every company
 *     php cron/sms_worker.php --no-companies     # main database only
 *     BMS_TENANT_ID=7 php cron/sms_worker.php    # one company
 *
 * Each database is drained under a MySQL lock, so an overlapping tick never sends the same
 * queue twice. Exit code 1 when any company's run failed.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/../core/sms.php';
require_once __DIR__ . '/../core/sms_jobs.php';
global $pdo;

$label = smsJobIsChild() ? 'company #' . (int)getenv('BMS_TENANT_ID') : 'main database';
$failed = 0;

try {
    $lockName = 'bms_sms_worker_' . (function_exists('bmsCurrentDbName') ? bmsCurrentDbName() : 'main');
    $got = (int)$pdo->query('SELECT GET_LOCK(' . $pdo->quote(substr($lockName, 0, 64)) . ', 0)')->fetchColumn();
    if ($got !== 1) {
        echo "$label: another worker is running; skipped.\n";
    } else {
        // Scheduled customer messages (credit reminders, overdue invoices): once an hour, 08:00-19:59, only when
        // the company switched them on (core/sms_events.php). Queued here, sent by the drain just below.
        require_once __DIR__ . '/../core/sms_events.php';
        $scan = smsEventsScan($pdo);
        if ($scan['ran']) echo "$label: reminders queued {$scan['credit_reminder']}, overdue invoices queued {$scan['invoice_overdue']}\n";
        // Outcomes settled and delivery reports read by cron/sms_status.php: copied into this company's own log.
        if (($syncTid = smsCurrentTenantId()) !== null) {
            require_once __DIR__ . '/../core/sms_delivery.php';
            $sy = smsOutboxSyncFromWallet($pdo, $syncTid);
            if ($sy['settled'] + $sy['delivery'] > 0) echo "$label: outcomes settled {$sy['settled']}, delivery reports {$sy['delivery']}\n";
        }
        $s = smsDrainQueue($pdo);
        echo "$label: claimed {$s['claimed']}, sent {$s['sent']}, failed {$s['failed']}, "
           . "released {$s['released']}, cancelled {$s['cancelled']}\n";
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote(substr($lockName, 0, 64)) . ')');
    }
} catch (Throwable $e) {
    $failed++;
    echo "$label: FAILED " . $e->getMessage() . "\n";
}

// Platform notices to company owners (subscription ending, access stopped, payment recorded; phase 7): the parent
// run only, since they live in the control database and are paid from the reserve.
if (!smsJobIsChild()) {
    try {
        require_once __DIR__ . '/../core/sms_notices.php';
        $ns = smsNoticesScan();
        if ($ns['ran']) echo "owner notices: subscription ending {$ns['subscription_ending']}, access stopped {$ns['access_stopped']}, payments {$ns['payment_recorded']}\n";
    } catch (Throwable $e) {
        echo "owner notices: FAILED " . $e->getMessage() . "\n";
        $failed++;
    }
}

if (!smsJobIsChild() && !in_array('--no-companies', $argv ?? [], true)) {
    try {
        $targets = smsJobTargets(function_exists('bmsCurrentDbName') ? bmsCurrentDbName() : (defined('DB_NAME') ? DB_NAME : null));
    } catch (Throwable $e) {
        $targets = [];
        echo "companies not read: " . $e->getMessage() . "\n";
        $failed++;
    }
    foreach (smsJobRunAll(__FILE__, $targets, 600) as $c) {
        $lines = trim($c['output'] . "\n" . $c['error']);
        echo "== company #{$c['id']} ({$c['subdomain']}) exit={$c['exit']}" . ($lines !== '' ? "\n   " . str_replace("\n", "\n   ", $lines) : '') . "\n";
        if ($c['exit'] !== 0) $failed++;
    }
}

exit($failed > 0 ? 1 : 0);
