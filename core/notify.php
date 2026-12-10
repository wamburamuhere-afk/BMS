<?php
/**
 * core/notify.php
 * ---------------------------------------------------------------------------
 * Phase 2 — core helpers for the Smart Notification Engine.
 *
 *   usersWithPermission()  — WHO can act on an area (RBAC; generalized from
 *                            cron/check_document_expiry.php).
 *   createNotification()   — single writer for the in-app `notifications` table.
 *   notifClaimDedupe()     — "fire once" guard (idempotency).
 *   notifLog()             — best-effort audit into `notification_log`.
 *   resolveRecipients()    — WHO gets a given event (Phase 2: permission only;
 *                            Phase 3 will add project-scope + per-user prefs;
 *                            Phase 5 will add admin rule narrowing).
 *   dispatchEvent()        — the bus: event -> recipients -> in-app + log.
 *
 * Design: fail-safe. A notification problem must NEVER break the business action
 * that triggered it, so dispatchEvent() catches everything and returns a summary.
 * Email delivery is added in Phase 4 (channels/outbox); this phase is in-app only.
 */

require_once __DIR__ . '/../roots.php';
require_once __DIR__ . '/warehouse_scope.php';

if (!function_exists('usersWithPermission')) {
    /**
     * Active users whose role grants $verb on $pageKey — PLUS all admins.
     * Returns: [ user_id => ['user_id','email','name','role_id','prefs'] ].
     *
     * @param string $verb one of view|create|edit|delete|review|approve
     */
    function usersWithPermission(PDO $pdo, string $pageKey, string $verb = 'view'): array
    {
        $map = [
            'view' => 'can_view', 'create' => 'can_create', 'edit' => 'can_edit',
            'delete' => 'can_delete', 'review' => 'can_review', 'approve' => 'can_approve',
        ];
        $col = $map[strtolower(trim($verb))] ?? 'can_view'; // whitelist -> safe to interpolate

        $sql = "
            SELECT DISTINCT u.user_id, u.email, u.phone, u.first_name, u.last_name, u.username,
                            u.role_id, u.notification_preferences,
                            (CASE WHEN COALESCE(r.is_admin,0) = 1 OR COALESCE(u.is_admin,0) = 1 OR u.role_id = 1
                                  THEN 1 ELSE 0 END) AS is_admin
            FROM users u
            JOIN roles r ON u.role_id = r.role_id
            WHERE u.is_active = 1
              AND (
                    COALESCE(r.is_admin, 0) = 1
                 OR COALESCE(u.is_admin, 0) = 1
                 OR u.role_id = 1
                 OR u.role_id IN (
                        SELECT rp.role_id
                        FROM role_permissions rp
                        JOIN permissions p ON p.permission_id = rp.permission_id
                        WHERE p.page_key = ? AND rp.`$col` = 1
                    )
              )
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$pageKey]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
            if ($name === '') $name = $r['username'] ?? ('User #' . $r['user_id']);
            $out[(int)$r['user_id']] = [
                'user_id'  => (int)$r['user_id'],
                'email'    => trim((string)$r['email']),
                'phone'    => trim((string)($r['phone'] ?? '')),
                'name'     => $name,
                'role_id'  => (int)$r['role_id'],
                'is_admin' => ((int)($r['is_admin'] ?? 0) === 1),
                'prefs'    => $r['notification_preferences'] ?? null,
            ];
        }
        return $out;
    }
}

if (!function_exists('createNotification')) {
    /**
     * Insert one in-app notification. Returns the new notification_id (0 on failure).
     * $p keys: title, message, type, event_key, category, priority/severity,
     *          action_url, project_id, customer_id, document_id, loan_id.
     */
    function createNotification(PDO $pdo, int $userId, array $p): int
    {
        if ($userId <= 0) return 0;

        $validType = ['loan', 'payment', 'system', 'report', 'alert'];
        $type = in_array(($p['type'] ?? 'alert'), $validType, true) ? ($p['type'] ?? 'alert') : 'alert';

        $validPrio = ['low', 'medium', 'high'];
        $prio = $p['priority'] ?? $p['severity'] ?? 'medium';
        if (!in_array($prio, $validPrio, true)) $prio = 'medium';

        try {
            // Which record the alert is about (2026-11-10, core/restaurant_alerts_schema.php) — lets notifResolve()
            // clear everyone's copy once someone acted. Only once the columns exist (a database not migrated yet
            // keeps working exactly as before).
            static $hasEntity = [];
            $k = spl_object_id($pdo);
            if (!isset($hasEntity[$k])) {
                try { $hasEntity[$k] = (bool)$pdo->query("SHOW COLUMNS FROM notifications LIKE 'entity_id'")->fetch(); }
                catch (Throwable $e) { $hasEntity[$k] = false; }
            }
            if ($hasEntity[$k] && !empty($p['entity_type']) && !empty($p['entity_id'])) {
                $stmt = $pdo->prepare("
                    INSERT INTO notifications
                        (user_id, title, message, type, event_key, entity_type, entity_id, category, priority, is_read,
                         loan_id, customer_id, document_id, project_id, action_url, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, NOW())
                ");
                $stmt->execute([
                    $userId, (string)($p['title'] ?? 'Notification'), (string)($p['message'] ?? ''), $type,
                    $p['event_key'] ?? null, mb_substr((string)$p['entity_type'], 0, 50), (int)$p['entity_id'],
                    $p['category'] ?? null, $prio,
                    isset($p['loan_id'])     ? (int)$p['loan_id']     : null,
                    isset($p['customer_id']) ? (int)$p['customer_id'] : null,
                    isset($p['document_id']) ? (int)$p['document_id'] : null,
                    isset($p['project_id'])  ? (int)$p['project_id']  : null,
                    $p['action_url'] ?? null,
                ]);
                return (int)$pdo->lastInsertId();
            }
            $stmt = $pdo->prepare("
                INSERT INTO notifications
                    (user_id, title, message, type, event_key, category, priority, is_read,
                     loan_id, customer_id, document_id, project_id, action_url, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $userId,
                (string)($p['title'] ?? 'Notification'),
                (string)($p['message'] ?? ''),
                $type,
                $p['event_key'] ?? null,
                $p['category'] ?? null,
                $prio,
                isset($p['loan_id'])     ? (int)$p['loan_id']     : null,
                isset($p['customer_id']) ? (int)$p['customer_id'] : null,
                isset($p['document_id']) ? (int)$p['document_id'] : null,
                isset($p['project_id'])  ? (int)$p['project_id']  : null,
                $p['action_url'] ?? null,
            ]);
            return (int)$pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('createNotification failed: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('notifResolve')) {
    /**
     * Someone acted on it: mark every unread copy of this alert about these records as read (the cashier
     * confirmed the order, the storekeeper answered the request, the waiter received the food).
     * Returns how many were cleared. Never throws.
     */
    function notifResolve(PDO $pdo, string $eventKey, string $entityType, array $entityIds): int
    {
        $ids = array_values(array_filter(array_map('intval', $entityIds), fn($i) => $i > 0));
        if (!$ids) return 0;
        try {
            if (!$pdo->query("SHOW COLUMNS FROM notifications LIKE 'entity_id'")->fetch()) return 0;
            $in = implode(',', array_fill(0, count($ids), '?'));
            $set = $pdo->query("SHOW COLUMNS FROM notifications LIKE 'read_at'")->fetch() ? 'is_read = 1, read_at = COALESCE(read_at, NOW())' : 'is_read = 1';
            $st = $pdo->prepare("UPDATE notifications SET $set
                                  WHERE is_read = 0 AND event_key = ? AND entity_type = ? AND entity_id IN ($in)");
            $st->execute(array_merge([$eventKey, $entityType], $ids));
            return $st->rowCount();
        } catch (Throwable $e) {
            error_log('notifResolve: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('notifLangFor')) {
    /** The language a person reads BMS in: the organisation's language when one is set, else their own choice. */
    function notifLangFor(int $userId): string
    {
        $org = function_exists('orgLanguage') ? orgLanguage() : null;
        if ($org) return $org;
        // read fresh (get_setting() caches the whole table once per request — a language saved later in the
        // same run would be missed)
        $l = 'en';
        try {
            global $pdo;
            if ($pdo instanceof PDO) {
                $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1");
                $st->execute(['user_language_' . $userId]);
                $v = $st->fetchColumn();
                if ($v !== false && $v !== null && $v !== '') $l = (string)$v;
            }
        } catch (Throwable $e) {
            $l = function_exists('get_setting') ? (string)get_setting('user_language_' . $userId, 'en') : 'en';
        }
        return in_array($l, defined('SUPPORTED_LANGUAGES') ? SUPPORTED_LANGUAGES : ['en'], true) ? $l : 'en';
    }
}

if (!function_exists('notifText')) {
    /**
     * Translate an alert's text into one language without touching the page's own language.
     * $spec: 'Plain key' | [format, [args…]] — an argument may itself be a [format, [args]] (e.g. "Table %s").
     */
    function notifText($spec, string $lang): string
    {
        static $cat = [];
        if (!isset($cat[$lang])) {
            $en = (defined('LANG_DIR') && is_file(LANG_DIR . '/en.php')) ? (include LANG_DIR . '/en.php') : [];
            $loc = ($lang !== 'en' && defined('LANG_DIR') && is_file(LANG_DIR . "/$lang.php")) ? (include LANG_DIR . "/$lang.php") : [];
            $cat[$lang] = array_merge(is_array($en) ? $en : [], is_array($loc) ? $loc : []);
        }
        $tr = fn(string $k) => (isset($cat[$lang][$k]) && $cat[$lang][$k] !== '') ? $cat[$lang][$k] : $k;
        if (is_string($spec)) return $tr($spec);
        if (!is_array($spec) || !isset($spec[0])) return '';
        $args = array_map(fn($a) => is_array($a) ? notifText($a, $lang) : (string)$a, (array)($spec[1] ?? []));
        $fmt = $tr((string)$spec[0]);
        try { return $args ? vsprintf($fmt, $args) : $fmt; } catch (Throwable $e) { return vsprintf((string)$spec[0], $args); }
    }
}

if (!function_exists('notifClaimDedupe')) {
    /**
     * Atomically claim a dedupe key. Returns true only the FIRST time a given
     * key is seen (so the caller fires exactly once). Best-effort: on any error
     * it returns true so a logging glitch never suppresses a real notification.
     */
    function notifClaimDedupe(PDO $pdo, string $key): bool
    {
        $key = substr($key, 0, 191);
        try {
            $stmt = $pdo->prepare("INSERT IGNORE INTO notification_dedupe (dedupe_key) VALUES (?)");
            $stmt->execute([$key]);
            return $stmt->rowCount() > 0; // 0 => already existed
        } catch (Throwable $e) {
            error_log('notifClaimDedupe error: ' . $e->getMessage());
            return true;
        }
    }
}

if (!function_exists('notifLog')) {
    /** Best-effort audit row. Never throws. */
    function notifLog(PDO $pdo, array $r): void
    {
        try {
            $pdo->prepare("
                INSERT INTO notification_log
                    (event_key, recipient_user_id, channel, status, entity_type, entity_id, detail)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $r['event_key'] ?? null,
                isset($r['recipient_user_id']) ? (int)$r['recipient_user_id'] : null,
                $r['channel'] ?? 'inapp',
                $r['status'] ?? 'created',
                $r['entity_type'] ?? null,
                isset($r['entity_id']) ? (int)$r['entity_id'] : null,
                isset($r['detail']) ? substr((string)$r['detail'], 0, 255) : null,
            ]);
        } catch (Throwable $e) {
            error_log('notifLog error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('notifUserMuted')) {
    /**
     * Has the user muted this event/category in their notification_preferences?
     * Backward-compatible: prefs is whatever JSON the settings form saved; if the
     * mute keys aren't present, the user is NOT muted (so existing arbitrary prefs
     * never accidentally suppress notifications).
     *
     * Recognised keys:
     *   notifications_enabled : false/'0'/'off' => mute everything
     *   muted_events          : string[] of event_keys
     *   muted_categories      : string[] of categories/modules
     */
    function notifUserMuted($prefs, string $eventKey, string $category): bool
    {
        if ($prefs === null || $prefs === '') return false;
        $p = is_array($prefs) ? $prefs : json_decode((string)$prefs, true);
        if (!is_array($p)) return false;

        if (array_key_exists('notifications_enabled', $p)) {
            $v = $p['notifications_enabled'];
            if ($v === false || $v === 0 || $v === '0' || $v === 'false' || $v === 'off') return true;
        }
        $me = $p['muted_events'] ?? [];
        if (is_array($me) && $eventKey !== '' && in_array($eventKey, $me, true)) return true;
        $mc = $p['muted_categories'] ?? [];
        if (is_array($mc) && $category !== '' && in_array($category, $mc, true)) return true;

        return false;
    }
}

if (!function_exists('resolveRecipients')) {
    /**
     * WHO should receive this event =
     *   users with the required permission on the event's page_key   (RBAC)
     *   ∩ (if scope-aware & a project is given) admins + users assigned to that project
     *   − users who muted this event/category in their preferences.
     *
     * (Phase 5 will additionally intersect with admin-configured rules.)
     *
     * @param array $event row from notification_events
     */
    function resolveRecipients(PDO $pdo, array $event, array $ctx = [], ?array $overrideRules = null): array
    {
        $pageKey = (string)($event['page_key'] ?? '');
        $verb    = (string)($event['required_verb'] ?? 'view');
        if ($pageKey === '') return [];

        $recipients = usersWithPermission($pdo, $pageKey, $verb);
        if (!$recipients) return [];

        // ── Project-scope filter ──────────────────────────────────────────
        // A scope-aware event tied to a specific project goes only to admins
        // plus users assigned to that project (user_projects). A scope-aware
        // event with no project (company-wide instance) is NOT narrowed.
        $scopeAware = ((int)($event['scope_aware'] ?? 0) === 1);
        $projectId  = isset($ctx['project_id']) ? (int)$ctx['project_id'] : 0;
        if ($scopeAware && $projectId > 0) {
            $assignedSet = [];
            try {
                $st = $pdo->prepare("SELECT user_id FROM user_projects WHERE project_id = ?");
                $st->execute([$projectId]);
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $aid) $assignedSet[(int)$aid] = true;
            } catch (Throwable $e) {
                error_log('resolveRecipients scope lookup: ' . $e->getMessage());
            }
            foreach ($recipients as $uid => $u) {
                if (!empty($u['is_admin'])) continue;          // admins always in scope
                if (!isset($assignedSet[$uid])) unset($recipients[$uid]);
            }
        }

        // ── Warehouse-scope filter ────────────────────────────────────────
        // Phase 17 (pos_upgrade_plan.md §8) — same shape as the project-scope
        // filter above, for events tied to a specific warehouse (e.g. an
        // expiring batch). Reuses Phase 6's ACL via warehouseIdsForUser()
        // (core/warehouse_scope.php) computed per-candidate-recipient, since
        // $_SESSION-based scope only exists for the currently logged-in user.
        $warehouseId = isset($ctx['warehouse_id']) ? (int)$ctx['warehouse_id'] : 0;
        if ($scopeAware && $warehouseId > 0) {
            foreach ($recipients as $uid => $u) {
                if (!empty($u['is_admin'])) continue; // admins always in scope
                $ids = warehouseIdsForUser($pdo, (int)$uid, false);
                if (in_array('*', $ids, true)) continue; // grant-all
                if (!in_array($warehouseId, $ids, true)) unset($recipients[$uid]);
            }
        }

        // ── Per-user mute preferences ─────────────────────────────────────
        $eventKey = (string)($event['event_key'] ?? '');
        $category = (string)($ctx['category'] ?? ($event['module'] ?? ''));
        foreach ($recipients as $uid => $u) {
            if (notifUserMuted($u['prefs'] ?? null, $eventKey, $category)) {
                unset($recipients[$uid]);
            }
        }

        // ── Record owners (customer_visit_followups_plan.md D8/D9) ─────────
        // $ctx['owner_user_ids'] = the people one record belongs to (e.g. the staff
        // member who recorded a customer visit). They are who a 'record_owner' rule
        // matches. With $ctx['private_to_owners'] the record is private to them: any
        // non-admin outside that list is dropped HERE, before rules, so no rule can
        // widen it; admins stay unless $ctx['admins_may_see'] === false.
        $owners = array_flip(array_map('intval', (array)($ctx['owner_user_ids'] ?? [])));
        if (!empty($ctx['private_to_owners'])) {
            $adminsOk = ($ctx['admins_may_see'] ?? true) !== false;
            foreach ($recipients as $uid => $u) {
                if (isset($owners[(int)$uid])) continue;
                if (!empty($u['is_admin']) && $adminsOk) continue;
                unset($recipients[$uid]);
            }
        }

        // ── Admin-configured rules: narrow the audience + decide channels ──
        // The set above is the SECURITY CEILING (RBAC ∩ scope − mutes). Rules can
        // only narrow WITHIN it, so a rule pointing at someone without access is
        // silently ignored (a key safety property). When no active rule exists for
        // the event, fall back to: in-app for everyone + email if the global toggle
        // is on (keeps prior behaviour until the admin configures routing).
        $rules = $overrideRules;
        if ($rules === null) {
            try {
                // SELECT *: channel_sms (platform SMS, sms_plan.md phase 6) exists once core/sms_schema.php ran.
                $rs = $pdo->prepare("SELECT * FROM notification_rules WHERE event_key = ? AND is_active = 1");
                $rs->execute([$eventKey]);
                $rules = $rs->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                error_log('resolveRecipients rules: ' . $e->getMessage());
                $rules = [];
            }
        }

        if (empty($rules)) {
            $emailDefault = function_exists('get_setting') && (string)get_setting('enable_email_notifications', '0') === '1';
            foreach ($recipients as $uid => &$u) {
                $u['channels'] = ['inapp' => true, 'email' => $emailDefault];
            }
            unset($u);
            return $recipients;
        }

        $out = [];
        foreach ($recipients as $uid => $u) {
            $inapp = false; $email = false; $sms = false; $matched = false;
            foreach ($rules as $r) {
                $tt  = $r['target_type'] ?? 'permission';
                $tid = isset($r['target_id']) ? (int)$r['target_id'] : 0;
                $hit = ($tt === 'permission')                                    // everyone with access
                    || ($tt === 'role' && (int)$u['role_id'] === $tid)          // a specific role
                    || ($tt === 'user' && (int)$uid === $tid)                   // a specific user
                    || ($tt === 'record_owner' && isset($owners[(int)$uid]))    // whoever the record belongs to
                    || ($tt === 'admins' && !empty($u['is_admin']));            // every admin, however made admin
                if ($hit) {
                    $matched = true;
                    if (!empty($r['channel_inapp'])) $inapp = true;
                    if (!empty($r['channel_email'])) $email = true;
                    if (!empty($r['channel_sms'])) $sms = true;
                }
            }
            if ($matched) {
                $u['channels'] = ['inapp' => $inapp, 'email' => $email, 'sms' => $sms];
                $out[$uid] = $u;
            }
        }
        return $out;
    }
}

if (!function_exists('previewRecipients')) {
    /**
     * For the admin UI: exactly who would receive $eventKey right now (a
     * company-wide instance), with their channels. Pass $overrideRules to preview
     * an UNSAVED rule set live in the form. Returns a display-friendly list.
     */
    function previewRecipients(PDO $pdo, string $eventKey, ?array $overrideRules = null): array
    {
        $ev = $pdo->prepare("SELECT * FROM notification_events WHERE event_key = ? LIMIT 1");
        $ev->execute([$eventKey]);
        $event = $ev->fetch(PDO::FETCH_ASSOC);
        if (!$event) return [];

        $recips = resolveRecipients($pdo, $event, [], $overrideRules);
        $out = [];
        foreach ($recips as $uid => $u) {
            $out[] = [
                'user_id'  => (int)$uid,
                'name'     => $u['name'] ?? '',
                'email'    => $u['email'] ?? '',
                'phone'    => $u['phone'] ?? '',
                'is_admin' => !empty($u['is_admin']),
                'channels' => $u['channels'] ?? ['inapp' => true, 'email' => false],
            ];
        }
        return $out;
    }
}

if (!function_exists('enqueueEmail')) {
    /**
     * Queue one email into notification_outbox. Deduped by dedupe_key (UNIQUE),
     * so calling twice for the same recipient/event/period enqueues once.
     * Returns true only when a NEW row was queued.
     */
    function enqueueEmail(PDO $pdo, array $r): bool
    {
        if (empty($r['to_email'])) return false;
        try {
            $stmt = $pdo->prepare("
                INSERT IGNORE INTO notification_outbox
                    (event_key, recipient_user_id, to_email, channel, subject, body, status,
                     dedupe_key, entity_type, entity_id, scheduled_for)
                VALUES (?, ?, ?, ?, ?, ?, 'queued', ?, ?, ?, ?)
            ");
            $stmt->execute([
                $r['event_key'] ?? null,
                isset($r['recipient_user_id']) ? (int)$r['recipient_user_id'] : null,
                (string)$r['to_email'],
                $r['channel'] ?? 'email',
                substr((string)($r['subject'] ?? 'Notification'), 0, 255),
                (string)($r['body'] ?? ''),
                isset($r['dedupe_key']) ? substr((string)$r['dedupe_key'], 0, 191) : null,
                $r['entity_type'] ?? null,
                isset($r['entity_id']) ? (int)$r['entity_id'] : null,
                // Test servers set BMS_NOTIF_HOLD_EMAIL=1 so a queued test email is parked (never
                // sent to a real inbox) until the test deletes it. Never set in production.
                getenv('BMS_NOTIF_HOLD_EMAIL') === '1' ? '2099-12-31 00:00:00' : ($r['scheduled_for'] ?? null),
            ]);
            return $stmt->rowCount() > 0;
        } catch (Throwable $e) {
            error_log('enqueueEmail: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('processNotificationOutbox')) {
    /**
     * Send up to $limit due emails from the queue. Idempotent and safe to run
     * from cron AND from the header.php throttle. Retries failed sends up to
     * max_attempts; gives up (status='failed') after that. Never throws.
     *
     * @return array ['processed'=>int,'sent'=>int,'failed'=>int,'retry'=>int]
     */
    function processNotificationOutbox(PDO $pdo, int $limit = 25): array
    {
        require_once __DIR__ . '/mailer.php';
        $sum = ['processed' => 0, 'sent' => 0, 'failed' => 0, 'retry' => 0];

        try {
            $rows = $pdo->prepare("
                SELECT * FROM notification_outbox
                WHERE status IN ('queued', 'failed')
                  AND attempts < max_attempts
                  AND (scheduled_for IS NULL OR scheduled_for <= NOW())
                ORDER BY id ASC
                LIMIT " . (int)$limit
            );
            $rows->execute();
            $items = $rows->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('processNotificationOutbox fetch: ' . $e->getMessage());
            return $sum;
        }

        $upd = $pdo->prepare("
            UPDATE notification_outbox
               SET status = ?, attempts = ?, last_error = ?, sent_at = ?
             WHERE id = ?
        ");

        foreach ($items as $row) {
            $sum['processed']++;
            $attempts = (int)$row['attempts'] + 1;
            $ok = false;
            $err = null;

            if (($row['channel'] ?? 'email') === 'email') {
                $ok = sendEmail($row['to_email'], (string)$row['subject'], (string)$row['body'], ['wrap' => true]);
                if (!$ok) $err = mailer_last_error();
            } else {
                $err = 'unsupported channel: ' . $row['channel']; // WhatsApp/SMS land here later
            }

            if ($ok) {
                $upd->execute(['sent', $attempts, null, date('Y-m-d H:i:s'), $row['id']]);
                $sum['sent']++;
                notifLog($pdo, ['event_key' => $row['event_key'], 'recipient_user_id' => $row['recipient_user_id'],
                                'channel' => $row['channel'], 'status' => 'sent',
                                'entity_type' => $row['entity_type'], 'entity_id' => $row['entity_id']]);
            } else {
                $giveUp = $attempts >= (int)$row['max_attempts'];
                $upd->execute([$giveUp ? 'failed' : 'queued', $attempts, substr((string)$err, 0, 255), null, $row['id']]);
                $giveUp ? $sum['failed']++ : $sum['retry']++;
                notifLog($pdo, ['event_key' => $row['event_key'], 'recipient_user_id' => $row['recipient_user_id'],
                                'channel' => $row['channel'], 'status' => $giveUp ? 'failed' : 'retry',
                                'entity_type' => $row['entity_type'], 'entity_id' => $row['entity_id'],
                                'detail' => $err]);
            }
        }
        return $sum;
    }
}

if (!function_exists('aiSummarizeNotifications')) {
    /**
     * Turn a user's pending notification items into a short prioritized HTML
     * briefing. Uses the provider-agnostic aiComplete() when AI is configured;
     * otherwise returns a deterministic grouped list. Never throws.
     *
     * @param array $items each: ['title','message','priority'(low|medium|high)]
     */
    function aiSummarizeNotifications(array $items): string
    {
        $fallback = function () use ($items) {
            $byPrio = ['high' => [], 'medium' => [], 'low' => []];
            foreach ($items as $it) {
                $p = in_array(($it['priority'] ?? 'medium'), ['high', 'medium', 'low'], true) ? $it['priority'] : 'medium';
                $byPrio[$p][] = $it;
            }
            $html = '<p>You have <strong>' . count($items) . '</strong> item(s) needing attention:</p>';
            foreach (['high' => 'Urgent', 'medium' => 'Important', 'low' => 'For information'] as $k => $lbl) {
                if (empty($byPrio[$k])) continue;
                $html .= '<p style="margin:10px 0 4px;"><strong>' . $lbl . '</strong></p><ul style="margin:0 0 8px;">';
                foreach ($byPrio[$k] as $it) {
                    $html .= '<li>' . htmlspecialchars((string)$it['title'], ENT_QUOTES, 'UTF-8')
                          . ' — ' . htmlspecialchars((string)$it['message'], ENT_QUOTES, 'UTF-8') . '</li>';
                }
                $html .= '</ul>';
            }
            return $html;
        };

        require_once __DIR__ . '/ai_service.php';
        if (!function_exists('aiConfigured') || !aiConfigured()) {
            return $fallback();
        }

        $lines = '';
        foreach ($items as $it) {
            $lines .= '- [' . ($it['priority'] ?? 'medium') . '] ' . ($it['title'] ?? '') . ': ' . ($it['message'] ?? '') . "\n";
        }
        $messages = [
            ['role' => 'system', 'content' =>
                'You are an assistant for a Tanzanian business management system (ERP). Summarize the '
              . 'user\'s pending notifications into a brief, prioritized daily briefing in simple business '
              . 'English. Group by urgency (most urgent first), be concise, no preamble or sign-off. '
              . 'Output simple HTML using only <p>, <ul>, <li>, <strong>.'],
            ['role' => 'user', 'content' => "My pending notifications:\n" . $lines],
        ];
        $res = aiComplete($messages, ['feature' => 'notif_digest', 'max_tokens' => 500, 'temperature' => 0.3]);
        if (!empty($res['ok']) && trim((string)$res['text']) !== '') {
            return (string)$res['text'];
        }
        return $fallback(); // AI failed/blocked → deterministic briefing
    }
}

if (!function_exists('sendNotificationDigests')) {
    /**
     * Build and queue ONE daily digest email per user who has unread engine
     * notifications. Opt-in (notif_digest_enabled) and gated by the master switch
     * + global email toggle. Deduped per user per day. Never throws.
     *
     * @return array ['users'=>int,'queued'=>int]
     */
    function sendNotificationDigests(PDO $pdo): array
    {
        $sum = ['users' => 0, 'queued' => 0];

        $on = function (string $k, string $def = '0') {
            return function_exists('get_setting') && (string)get_setting($k, $def) === '1';
        };
        if (!$on('notif_master_enabled', '1') || !$on('notif_digest_enabled') || !$on('enable_email_notifications')) {
            return $sum;
        }

        try {
            $users = $pdo->query("
                SELECT DISTINCT n.user_id, u.email,
                       TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''))) AS name
                FROM notifications n
                JOIN users u ON u.user_id = n.user_id
                WHERE n.is_read = 0 AND n.event_key IS NOT NULL
                  AND u.is_active = 1 AND u.email IS NOT NULL AND u.email <> ''
            ")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('sendNotificationDigests users: ' . $e->getMessage());
            return $sum;
        }

        $itemStmt = $pdo->prepare("
            SELECT title, message, priority, event_key
            FROM notifications
            WHERE user_id = ? AND is_read = 0 AND event_key IS NOT NULL
            ORDER BY FIELD(priority,'high','medium','low'), created_at DESC
            LIMIT 30
        ");

        foreach ($users as $u) {
            $uid = (int)$u['user_id'];
            $itemStmt->execute([$uid]);
            $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
            if (!$items) continue;
            $sum['users']++;

            $bodyInner = aiSummarizeNotifications($items);
            $dedupe = 'digest|u' . $uid . '|' . date('Y-m-d');
            if (enqueueEmail($pdo, [
                'event_key'         => 'digest.daily',
                'recipient_user_id' => $uid,
                'to_email'          => $u['email'],
                'subject'           => 'Your BMS daily summary — ' . date('d M Y'),
                'body'              => $bodyInner,
                'dedupe_key'        => $dedupe,
            ])) {
                $sum['queued']++;
            }
        }
        return $sum;
    }
}

if (!function_exists('notifSmsAllowed')) {
    /**
     * May notifications go out by SMS in this company right now? Its "Staff alerts by SMS" switch (SMS page) — read
     * once per request — and the platform SMS code present. Whether the company may send at all is checked by queueSms.
     */
    function notifSmsAllowed(PDO $pdo): bool
    {
        static $memo = [];
        $k = function_exists('bmsCurrentDbName') ? bmsCurrentDbName() : 'main';
        if (array_key_exists($k, $memo)) return $memo[$k];
        if (!is_file(__DIR__ . '/sms.php') || !is_file(__DIR__ . '/sms_events.php')) return $memo[$k] = false;
        require_once __DIR__ . '/sms.php';
        require_once __DIR__ . '/sms_events.php';
        return $memo[$k] = smsEventSwitchedOn($pdo, 'staff_alerts');
    }
}

if (!function_exists('dispatchEvent')) {
    /**
     * The bus. Resolve recipients for $eventKey and create in-app notifications
     * (deduped + logged). Returns a summary; never throws.
     *
     * $ctx keys (all optional): title, message, type, category, severity,
     *   action_url, project_id, customer_id, document_id, loan_id,
     *   entity_type, entity_id, dedupe_suffix (default = today), dedupe_key.
     */
    function dispatchEvent(PDO $pdo, string $eventKey, array $ctx = []): array
    {
        $summary = ['dispatched' => false, 'reason' => '', 'recipients' => 0, 'created' => 0, 'skipped' => 0, 'emailed' => 0, 'texted' => 0];
        try {
            // Master kill-switch (default ON when unset).
            if (function_exists('get_setting') && (string)get_setting('notif_master_enabled', '1') === '0') {
                $summary['reason'] = 'master_off';
                return $summary;
            }

            $ev = $pdo->prepare("SELECT * FROM notification_events WHERE event_key = ? LIMIT 1");
            $ev->execute([$eventKey]);
            $event = $ev->fetch(PDO::FETCH_ASSOC);
            if (!$event) {
                $summary['reason'] = 'unknown_event';
                notifLog($pdo, ['event_key' => $eventKey, 'channel' => 'inapp', 'status' => 'skipped', 'detail' => 'unknown event']);
                return $summary;
            }
            if ((int)$event['is_active'] !== 1) {
                $summary['reason'] = 'event_inactive';
                return $summary;
            }

            $recipients = resolveRecipients($pdo, $event, $ctx);
            $summary['recipients'] = count($recipients);

            $entityType = $ctx['entity_type'] ?? null;
            $entityId   = isset($ctx['entity_id']) ? (int)$ctx['entity_id'] : 0;
            $suffix     = $ctx['dedupe_suffix'] ?? date('Y-m-d');
            $base       = $eventKey . '|' . ($entityType ?? '') . '|' . $entityId . '|' . $suffix;

            $payload = [
                'title'       => $ctx['title']    ?? $event['title'],
                'message'     => $ctx['message']  ?? ($event['description'] ?? $event['title']),
                'type'        => $ctx['type']     ?? 'alert',
                'event_key'   => $eventKey,
                'category'    => $ctx['category'] ?? ($event['module'] ?? null),
                'priority'    => $ctx['severity'] ?? ($event['default_severity'] ?? 'medium'),
                'action_url'  => $ctx['action_url']  ?? null,
                'project_id'  => $ctx['project_id']  ?? null,
                'customer_id' => $ctx['customer_id'] ?? null,
                'document_id' => $ctx['document_id'] ?? null,
                'loan_id'     => $ctx['loan_id']     ?? null,
                'entity_type' => $entityType,
                'entity_id'   => $entityId ?: null,
            ];
            // Translatable text (2026-11-10): $ctx['i18n'] = ['title' => [format, args], 'message' => [format, args]]
            // — each person gets it in the language they read BMS in. Without it: the text as given (as before).
            $i18n = (isset($ctx['i18n']) && is_array($ctx['i18n'])) ? $ctx['i18n'] : null;
            $basePayload = $payload;

            foreach ($recipients as $uid => $u) {
                $payload = $basePayload;
                if ($i18n) {
                    $lang = notifLangFor((int)$uid);
                    if (isset($i18n['title']))   $payload['title']   = notifText($i18n['title'], $lang);
                    if (isset($i18n['message'])) $payload['message'] = notifText($i18n['message'], $lang);
                }
                // Channels were decided by resolveRecipients (rules or defaults).
                $ch = $u['channels'] ?? ['inapp' => true, 'email' => false];

                // ── In-app channel (own dedupe) ──
                if (!empty($ch['inapp'])) {
                    $dkIn = ($ctx['dedupe_key'] ?? $base) . '|u' . $uid . '|inapp';
                    if (notifClaimDedupe($pdo, $dkIn)) {
                        $nid = createNotification($pdo, (int)$uid, $payload);
                        if ($nid > 0) {
                            $summary['created']++;
                            notifLog($pdo, [
                                'event_key' => $eventKey, 'recipient_user_id' => $uid, 'channel' => 'inapp',
                                'status' => 'created', 'entity_type' => $entityType, 'entity_id' => $entityId,
                            ]);
                        }
                    } else {
                        $summary['skipped']++; // already in-app notified this period
                    }
                }

                // ── Email channel (own dedupe via the outbox unique key) ──
                if (!empty($ch['email']) && !empty($u['email'])) {
                    $dkEm = ($ctx['dedupe_key'] ?? $base) . '|u' . $uid . '|email';
                    $link = (string)($payload['action_url'] ?? '');
                    if ($link !== '' && stripos($link, 'http') !== 0) {
                        // Prefer a configured absolute base (cron/CLI-safe); else buildUrl() in web.
                        $linkBase = function_exists('get_setting') ? rtrim((string)get_setting('app_url', ''), '/') : '';
                        if ($linkBase !== '') {
                            $link = $linkBase . '/' . ltrim($link, '/');
                        } elseif (!empty($_SERVER['HTTP_HOST']) && function_exists('buildUrl')) {
                            $link = buildUrl(ltrim($link, '/'));
                        }
                    }
                    $body = '<p>' . htmlspecialchars((string)$payload['message'], ENT_QUOTES, 'UTF-8') . '</p>';
                    if ($link !== '') {
                        $body .= '<p><a href="' . htmlspecialchars($link, ENT_QUOTES, 'UTF-8')
                              . '" style="display:inline-block;padding:8px 16px;background:#0d6efd;color:#fff;'
                              . 'text-decoration:none;border-radius:6px;">Open in BMS</a></p>';
                    }
                    if (enqueueEmail($pdo, [
                        'event_key'        => $eventKey,
                        'recipient_user_id'=> $uid,
                        'to_email'         => $u['email'],
                        'subject'          => (string)$payload['title'],
                        'body'             => $body,
                        'dedupe_key'       => $dkEm,
                        'entity_type'      => $entityType,
                        'entity_id'        => $entityId,
                    ])) {
                        $summary['emailed']++;
                    }
                }

                // ── SMS channel (platform SMS, sms_plan.md phase 6): a rule with SMS ticked, the company's
                // "Staff alerts by SMS" switch on, and a phone on the user. Paid from the company's SMS balance;
                // queued (the worker sends), deduped like the other channels.
                if (!empty($ch['sms']) && trim((string)($u['phone'] ?? '')) !== '' && notifSmsAllowed($pdo)) {
                    $text = trim((string)$payload['title']);
                    $msg  = trim((string)$payload['message']);
                    if ($msg !== '' && $msg !== $text) $text .= ': ' . $msg;
                    if (mb_strlen($text) > 300) $text = mb_substr($text, 0, 297) . '...';
                    if (queueSms($pdo, (string)$u['phone'], $text, [
                        'context_type' => 'notif:' . $eventKey, 'context_id' => $entityId ?: null,
                        'warehouse_id' => isset($ctx['warehouse_id']) ? (int)$ctx['warehouse_id'] : null,
                        'dedupe_key'   => 'notif:' . substr(($ctx['dedupe_key'] ?? $base), 0, 150) . '|u' . $uid . '|sms',
                    ]) > 0) {
                        $summary['texted']++;
                    }
                }
            }

            $summary['dispatched'] = true;
            $summary['reason'] = 'ok';
            return $summary;
        } catch (Throwable $e) {
            error_log('dispatchEvent error: ' . $e->getMessage());
            $summary['reason'] = 'error: ' . $e->getMessage();
            return $summary;
        }
    }
}
