<?php
/**
 * core/sms_schema.php — the company-side tables of platform SMS (sms_plan.md section D).
 *
 * Shared by the tenant migration and the legacy-database migration so both stay identical.
 * Idempotent: CREATE TABLE IF NOT EXISTS and guarded ALTERs only, no DDL inside a transaction.
 *
 * The money side (balance, ledger, every message's accounting) is NOT here: it lives in the
 * control database (scripts/setup_control_db.php), where a company cannot change it and a
 * restored company backup cannot roll it back (sms_plan.md A10).
 */

if (!function_exists('smsSchemaColumnExists')) {
    function smsSchemaColumnExists(PDO $pdo, string $table, string $column): bool
    {
        try {
            $st = $pdo->prepare("SHOW COLUMNS FROM `$table` LIKE ?");
            $st->execute([$column]);
            return (bool)$st->fetch();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('smsSchemaTableExists')) {
    function smsSchemaTableExists(PDO $pdo, string $table): bool
    {
        try {
            $st = $pdo->prepare('SHOW TABLES LIKE ?');
            $st->execute([$table]);
            return (bool)$st->fetch();
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('smsEnsureTenantSchema')) {
    function smsEnsureTenantSchema(PDO $pdo, ?callable $log = null): void
    {
        $log = $log ?: static function (string $m): void {};

        // The company's own SMS queue and log. One row per message. The control database's
        // sms_messages row (same outbox id) holds the accounting; this row holds the text, which
        // only the company sees. Secrets (login codes) are stored masked (sms_plan.md A15).
        //   status: queued -> sending -> sent | failed | cancelled
        //   last_error 'claim:<pid>' marks a row the worker claimed (only those return to the queue).
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `sms_outbox` (
                `id`                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `recipient`           VARCHAR(20)  NOT NULL,
                `body`                TEXT         NOT NULL,
                `status`              ENUM('queued','sending','sent','failed','cancelled') NOT NULL DEFAULT 'queued',
                `attempts`            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                `max_attempts`        SMALLINT UNSIGNED NOT NULL DEFAULT 3,
                `next_attempt_at`     DATETIME     NULL DEFAULT NULL,
                `segments`            SMALLINT UNSIGNED NOT NULL DEFAULT 1,
                `cost`                DECIMAL(10,2) NULL DEFAULT NULL,
                `provider_message_id` VARCHAR(64)  NULL DEFAULT NULL,
                `delivery_status`     VARCHAR(20)  NULL DEFAULT NULL,
                `context_type`        VARCHAR(40)  NOT NULL DEFAULT 'manual',
                `context_id`          BIGINT UNSIGNED NULL DEFAULT NULL,
                `customer_id`         INT UNSIGNED NULL DEFAULT NULL,
                `warehouse_id`        INT UNSIGNED NULL DEFAULT NULL,
                `dedupe_key`          VARCHAR(191) NULL DEFAULT NULL,
                `created_by`          INT UNSIGNED NULL DEFAULT NULL,
                `last_error`          VARCHAR(255) NULL DEFAULT NULL,
                `created_at`          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at`          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                `sent_at`             DATETIME     NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_so_dedupe` (`dedupe_key`),
                KEY `idx_so_due` (`status`, `next_attempt_at`),
                KEY `idx_so_context` (`context_type`, `context_id`),
                KEY `idx_so_customer` (`customer_id`),
                KEY `idx_so_warehouse` (`warehouse_id`, `created_at`),
                KEY `idx_so_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $log('  [ok] sms_outbox');

        // BJP's own install only uses it (core/sms_bundles.php): which services sell SMS, and how many per unit
        // sold. Created everywhere, like vendor_subscription_services, so the schema is the same in every database.
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `vendor_sms_bundles` (
                `product_id`     INT          NOT NULL,
                `parts_per_unit` INT UNSIGNED NOT NULL,
                `created_by`     INT          NULL DEFAULT NULL,
                `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`product_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $log('  [ok] vendor_sms_bundles');

        // A customer who asked not to get SMS (core/sms_events.php). Manual and automatic customer messages skip them.
        if (smsSchemaTableExists($pdo, 'customers') && !smsSchemaColumnExists($pdo, 'customers', 'sms_opt_out')) {
            $pdo->exec("ALTER TABLE `customers` ADD COLUMN `sms_opt_out` TINYINT(1) NOT NULL DEFAULT 0");
        }
        $log('  [ok] customers.sms_opt_out');

        // Staff alerts by SMS (core/notify.php): a notification rule may also send by SMS.
        if (smsSchemaTableExists($pdo, 'notification_rules') && !smsSchemaColumnExists($pdo, 'notification_rules', 'channel_sms')) {
            $pdo->exec("ALTER TABLE `notification_rules` ADD COLUMN `channel_sms` TINYINT(1) NOT NULL DEFAULT 0 AFTER `channel_inapp`");
        }
        $log('  [ok] notification_rules.channel_sms');
    }
}
