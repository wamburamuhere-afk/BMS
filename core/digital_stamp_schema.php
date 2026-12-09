<?php
/**
 * core/digital_stamp_schema.php — tables, rights and notification event for
 * the Digital Stamp page (digital_stamp_plan.md §5, §6).
 *
 * Shared by the tenant and the legacy-database migrations so both stay
 * identical. Idempotent: safe to run any number of times (no DDL inside a
 * transaction; rows inserted only when missing).
 */

if (!function_exists('dstEnsureSchema')) {
    function dstEnsureSchema(PDO $pdo, ?callable $log = null): void
    {
        $log = $log ?: static function (string $m): void {};

        // The company's stamps. image/original/preview paths point into the
        // protected stamp folder (deny-all); the raw image is never sent to a
        // browser — only the preview (lower resolution, marked) is.
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `company_stamps` (
                `stamp_id`        INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `name`            VARCHAR(120) NOT NULL,
                `kind`            ENUM('seal','paid','received','approved','other') NOT NULL DEFAULT 'seal',
                `image_path`      VARCHAR(255) NOT NULL,
                `original_path`   VARCHAR(255) NOT NULL,
                `preview_path`    VARCHAR(255) NOT NULL,
                `image_w_px`      INT UNSIGNED NOT NULL DEFAULT 0,
                `image_h_px`      INT UNSIGNED NOT NULL DEFAULT 0,
                `width_mm`        DECIMAL(6,2) NOT NULL,
                `height_mm`       DECIMAL(6,2) NOT NULL,
                `ink_color`       CHAR(7) NOT NULL DEFAULT '#1c3aa0',
                `default_opacity` TINYINT UNSIGNED NOT NULL DEFAULT 90,
                `date_box_x`      DECIMAL(6,4) NULL DEFAULT NULL,
                `date_box_y`      DECIMAL(6,4) NULL DEFAULT NULL,
                `date_box_w`      DECIMAL(6,4) NULL DEFAULT NULL,
                `date_box_h`      DECIMAL(6,4) NULL DEFAULT NULL,
                `date_format`     VARCHAR(20) NOT NULL DEFAULT 'd/m/Y',
                `use_scope`       ENUM('all','chosen') NOT NULL DEFAULT 'all',
                `status`          ENUM('active','archived') NOT NULL DEFAULT 'active',
                `file_size`       BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `created_by`      INT UNSIGNED NULL DEFAULT NULL,
                `created_at`      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_by`      INT UNSIGNED NULL DEFAULT NULL,
                `updated_at`      DATETIME NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
                `archived_by`     INT UNSIGNED NULL DEFAULT NULL,
                `archived_at`     DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (`stamp_id`),
                KEY `idx_cs_status` (`status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Who may use a stamp when use_scope = 'chosen'.
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `company_stamp_users` (
                `stamp_id`   INT UNSIGNED NOT NULL,
                `user_id`    INT UNSIGNED NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`stamp_id`, `user_id`),
                KEY `idx_csu_user` (`user_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // One row per stamped download. file_size = original + stamped bytes,
        // so the company's storage quota (TENANT_STORAGE_TABLES) counts both.
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `stamped_documents` (
                `stamped_id`     INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `reference`      VARCHAR(40) NOT NULL,
                `title`          VARCHAR(255) NOT NULL,
                `original_path`  VARCHAR(255) NOT NULL,
                `original_hash`  CHAR(64) NOT NULL,
                `stamped_path`   VARCHAR(255) NOT NULL,
                `stamped_hash`   CHAR(64) NOT NULL,
                `hash_algorithm` VARCHAR(16) NOT NULL DEFAULT 'sha256',
                `page_count`     INT UNSIGNED NOT NULL DEFAULT 0,
                `original_size`  BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `stamped_size`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `file_size`      BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `stamped_by`     INT UNSIGNED NOT NULL,
                `stamped_at`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `ip_address`     VARCHAR(45) NULL DEFAULT NULL,
                `user_agent`     VARCHAR(255) NULL DEFAULT NULL,
                PRIMARY KEY (`stamped_id`),
                UNIQUE KEY `ux_sd_reference` (`reference`),
                KEY `idx_sd_by` (`stamped_by`, `stamped_at`),
                KEY `idx_sd_at` (`stamped_at`),
                KEY `idx_sd_stamped_hash` (`stamped_hash`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // One row per stamp placed on a page.
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `stamped_document_marks` (
                `mark_id`      INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `stamped_id`   INT UNSIGNED NOT NULL,
                `stamp_id`     INT UNSIGNED NOT NULL,
                `page_no`      INT UNSIGNED NOT NULL,
                `x_mm`         DECIMAL(8,2) NOT NULL,
                `y_mm`         DECIMAL(8,2) NOT NULL,
                `width_mm`     DECIMAL(6,2) NOT NULL,
                `height_mm`    DECIMAL(6,2) NOT NULL,
                `rotation_deg` DECIMAL(5,2) NOT NULL DEFAULT 0,
                `opacity`      TINYINT UNSIGNED NOT NULL DEFAULT 90,
                `date_text`    VARCHAR(40) NULL DEFAULT NULL,
                `signature_id` INT UNSIGNED NULL DEFAULT NULL,
                PRIMARY KEY (`mark_id`),
                KEY `idx_sdm_doc` (`stamped_id`),
                KEY `idx_sdm_stamp` (`stamp_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $log('  + digital stamp tables ready.');

        dstEnsurePermissions($pdo, $log);
        dstEnsureNotificationEvent($pdo, $log);
    }
}

if (!function_exists('dstPermissionRows')) {
    /** page_key => [page name, description]. Admins pass every check without a grant. */
    function dstPermissionRows(): array
    {
        return [
            'digital_stamp'        => ['Digital Stamp',
                'Stamp uploaded documents with company stamps this user may use, at their default size; see own stamping history'],
            'digital_stamp_manage' => ['Digital Stamp Library',
                'Upload, edit and archive company stamps, choose who may use each, resize stamps on documents, see everyone\'s stamping history'],
            'digital_stamp_verify' => ['Digital Stamp Check',
                'Check whether a file is exactly the copy that was stamped'],
        ];
    }
}

if (!function_exists('dstEnsurePermissions')) {
    function dstEnsurePermissions(PDO $pdo, callable $log): void
    {
        if (!$pdo->query("SHOW TABLES LIKE 'permissions'")->fetch()) {
            $log('  ~ no permissions table — skipped.');
            return;
        }
        // Rows only: no role is granted anything, so only admins have access
        // until an admin grants it on Roles (plan D2).
        $ins = $pdo->prepare("
            INSERT IGNORE INTO permissions (page_key, page_name, description, module_name)
            VALUES (?, ?, ?, 'Documents')
        ");
        foreach (dstPermissionRows() as $key => [$name, $desc]) {
            $ins->execute([$key, $name, $desc]);
            $log($ins->rowCount() ? "  + permission '$key' created." : "  ~ permission '$key' already present.");
        }
    }
}

if (!function_exists('dstEnsureNotificationEvent')) {
    /**
     * "A document was stamped" — sent when someone who is not an admin stamps
     * (plan §13 answer 1). The default rule (all admins, in-app) is added only
     * when the event is first created, so a rule an admin later removes on
     * Notification Rules is never put back by a re-run.
     */
    function dstEnsureNotificationEvent(PDO $pdo, callable $log): void
    {
        if (!$pdo->query("SHOW TABLES LIKE 'notification_events'")->fetch()) {
            $log('  ~ no notification_events table — skipped.');
            return;
        }
        $ev = $pdo->prepare("
            INSERT IGNORE INTO notification_events
                (event_key, title, description, module, page_key, required_verb, default_severity, scope_aware)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $ev->execute([
            'digital_stamp.used',
            'Document stamped',
            'A staff member who is not an admin stamped a document with a company stamp',
            'Documents', 'digital_stamp_manage', 'view', 'medium', 0,
        ]);
        if ($ev->rowCount() === 0) { $log("  ~ event 'digital_stamp.used' already present."); return; }
        $log("  + event 'digital_stamp.used' created.");
        if (!$pdo->query("SHOW TABLES LIKE 'notification_rules'")->fetch()) return;
        $pdo->prepare("
            INSERT INTO notification_rules (event_key, target_type, target_id, channel_email, channel_inapp, is_active, created_at)
            VALUES ('digital_stamp.used', 'admins', NULL, 0, 1, 1, NOW())
        ")->execute();
        $log('  + default rule: admins, in-app.');
    }
}
