<?php
require_once __DIR__ . '/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * core/tenant_admin.php
 * ---------------------
 * Tenant lifecycle operations for platform operators: suspend, activate, delete.
 *
 * The invariant every function here preserves: ONE TENANT AT A TIME. Suspending
 * or deleting a company must have no effect whatsoever on any other tenant, or
 * on the main application. Each operation touches exactly one registry row and,
 * for delete, exactly one database and one MySQL user — all named from that
 * row's own stored values, never computed or pattern-matched.
 *
 * Every operation is attributed. Cutting a company off from its own system, or
 * destroying its data, is not something the platform does anonymously.
 *
 * Public API:
 *   listTenants(?string $status = null): array
 *   getTenant(int $id): ?array
 *   tenantStats(): array
 *   suspendTenant(int $id, string $reason = ''): array
 *   activateTenant(int $id): array
 *   deleteTenant(int $id, string $typedName): array
 *   tenantAdminLog(?int $tenantId = null, int $limit = 50): array
 *   tenantUserDirectory(int $tenantId): ?array
 *   tenantPosSimpleModeStatus(int $tenantId): ?array
 *   setTenantPosSimpleMode(int $tenantId, bool $enabled, bool $locked): array
 */

require_once __DIR__ . '/control_db.php';
require_once __DIR__ . '/tenant_provisioner.php';
require_once __DIR__ . '/superadmin_auth.php';
require_once __DIR__ . '/feature_registry.php';

if (!function_exists('logTenantAdminAction')) {
    /**
     * Record a lifecycle action against a tenant.
     *
     * The operator's email is copied in rather than referenced, so the record of
     * who deleted a company survives that operator's own account being removed.
     */
    function logTenantAdminAction(?int $tenantId, ?string $subdomain, string $action, ?string $detail = null): void
    {
        try {
            $me = currentSuperadmin();
            getControlPdo()->prepare("
                INSERT INTO tenant_admin_log
                    (superadmin_id, actor_email, tenant_id, subdomain, action, detail, ip_address)
                VALUES (?,?,?,?,?,?,?)
            ")->execute([
                $me['id'] ?? null,
                $me['email'] ?? null,
                $tenantId, $subdomain, $action,
                $detail === null ? null : substr($detail, 0, 500),
                substr((string)($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45),
            ]);
        } catch (Throwable $e) {
            error_log('tenant_admin_log write failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('listTenants')) {
    /**
     * All tenants, newest first. Never returns encrypted credentials.
     *
     * @param string|null $status  Filter by status (trial/active/suspended/deleted)
     * @param array       $filters Additional filters: country, industry, company_size
     */
    function listTenants(?string $status = null, array $filters = []): array
    {
        $sql = "SELECT id, company_name, subdomain, db_name, db_username, db_host,
                       status, plan, owner_email,
                       owner_first_name, owner_last_name, owner_phone,
                       country, industry, company_size,
                       trial_ends_at, last_active_at,
                       billing_cycle, billing_amount_tzs, next_billing_date, payment_status,
                       subscription_ends_at, suspension_reason, grace_until,
                       max_users, max_storage_mb,
                       created_at, activated_at, suspended_at
                FROM tenants";
        $args  = [];
        $where = [];
        if ($status !== null && $status !== '') {
            if ($status === 'expired_trial') {
                $where[] = "status = 'trial' AND trial_ends_at < NOW()";
            } else {
                $where[] = "status = ?";
                $args[] = $status;
            }
        }
        foreach (['country', 'industry', 'company_size'] as $f) {
            if (!empty($filters[$f])) {
                $where[] = "{$f} = ?";
                $args[] = $filters[$f];
            }
        }
        if ($where) {
            $sql .= " WHERE " . implode(" AND ", $where);
        }
        $sql .= " ORDER BY created_at DESC, id DESC";

        $st = getControlPdo()->prepare($sql);
        $st->execute($args);
        return $st->fetchAll();
    }
}

if (!function_exists('getTenant')) {
    /**
     * One tenant. db_password_encrypted is deliberately NOT selected — no
     * superadmin page has any reason to hold a tenant's database password, so it
     * never enters a rendered page's variable scope in the first place.
     */
    function getTenant(int $id): ?array
    {
        $st = getControlPdo()->prepare("
            SELECT id, company_name, subdomain, db_name, db_username, db_host,
                   status, plan, owner_email,
                   owner_first_name, owner_last_name, owner_phone,
                   country, industry, company_size,
                   trial_ends_at, trial_extended_by, last_active_at,
                   notes, notes_updated_at, notes_updated_by,
                   billing_cycle, billing_amount_tzs, next_billing_date, payment_status,
                   subscription_ends_at, suspension_reason, grace_until, unsubscribed_at, max_users, max_storage_mb,
                   created_at, activated_at, suspended_at
            FROM tenants WHERE id = ? LIMIT 1
        ");
        $st->execute([$id]);
        $row = $st->fetch();
        if ($row === false) return null;

        // The paying BJP customer (customer_subscription_plan.md Phase 3) — read separately
        // so a control DB the operator has not upgraded yet still loads every tenant.
        try {
            $v = getControlPdo()->prepare("SELECT vendor_customer_id, vendor_customer_label FROM tenants WHERE id = ?");
            $v->execute([$id]);
            $row += (array)$v->fetch();
        } catch (Throwable $e) {
            // columns not there yet — the panel says so
        }

        // Per-tenant grace override (tenant_lifecycle_policy.php) — read separately
        // for the same reason; missing column = NULL = follow the platform default.
        try {
            $g = getControlPdo()->prepare("SELECT grace_days FROM tenants WHERE id = ?");
            $g->execute([$id]);
            $row += (array)$g->fetch();
        } catch (Throwable $e) {
            // column not there yet — tenantGraceDaysFor() falls back to the default
        }
        return $row;
    }
}

if (!function_exists('tenantStats')) {
    /** Counts by status plus trial-expiry urgency buckets. */
    function tenantStats(): array
    {
        $out = ['active' => 0, 'trial' => 0, 'suspended' => 0, 'archived' => 0, 'deleted' => 0];
        foreach (getControlPdo()->query("SELECT status, COUNT(*) AS n FROM tenants GROUP BY status") as $r) {
            $out[$r['status']] = (int)$r['n'];
        }
        $out['total'] = array_sum($out);

        // Trial urgency buckets (trials only, not yet expired)
        $cpdo = getControlPdo();
        $out['trial_expired'] = (int)$cpdo->query(
            "SELECT COUNT(*) FROM tenants WHERE status='trial' AND trial_ends_at < NOW()"
        )->fetchColumn();
        $out['trial_expiring_3d'] = (int)$cpdo->query(
            "SELECT COUNT(*) FROM tenants WHERE status='trial'
             AND trial_ends_at >= NOW() AND trial_ends_at <= DATE_ADD(NOW(), INTERVAL 3 DAY)"
        )->fetchColumn();
        $out['trial_expiring_7d'] = (int)$cpdo->query(
            "SELECT COUNT(*) FROM tenants WHERE status='trial'
             AND trial_ends_at >= NOW() AND trial_ends_at <= DATE_ADD(NOW(), INTERVAL 7 DAY)"
        )->fetchColumn();
        $out['expiring_soon'] = $out['trial_expiring_7d']; // alias used by dashboard tile

        return $out;
    }
}

if (!function_exists('suspendTenant')) {
    /**
     * Cut one tenant off. Its subdomain starts returning "Account suspended"
     * on the very next request (core/tenant_bootstrap.php reads status live), and
     * no other tenant is touched.
     *
     * Nothing is destroyed: the database, its data and its users are untouched,
     * so activateTenant() restores service immediately.
     *
     * @return array{ok:bool, error:?string}
     */
    function suspendTenant(int $id, string $reason = ''): array
    {
        $t = getTenant($id);
        if (!$t) return ['ok' => false, 'error' => t('Tenant not found.')];
        if ($t['status'] === 'deleted') {
            return ['ok' => false, 'error' => t('This tenant has been deleted and cannot be suspended.')];
        }
        if ($t['status'] === 'suspended') {
            return ['ok' => true, 'error' => null];   // already there; not an error
        }

        getControlPdo()->prepare("UPDATE tenants SET status='suspended', suspended_at=NOW(), suspension_reason='manual' WHERE id=?")
            ->execute([$id]);
        logTenantAdminAction($id, $t['subdomain'], 'suspend', $reason !== '' ? $reason : null);

        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('activateTenant')) {
    /**
     * Restore service to one tenant.
     *
     * @return array{ok:bool, error:?string}
     */
    function activateTenant(int $id): array
    {
        $t = getTenant($id);
        if (!$t) return ['ok' => false, 'error' => t('Tenant not found.')];
        if ($t['status'] === 'deleted') {
            // Its database and MySQL user are gone; flipping a flag would produce
            // a tenant that resolves to nothing and fails at connection time.
            return ['ok' => false, 'error' => t('This tenant has been deleted. Its database no longer exists, so it cannot be reactivated.')];
        }
        if ($t['status'] === 'active') {
            return ['ok' => true, 'error' => null];
        }

        getControlPdo()->prepare("
            UPDATE tenants
               SET status='active', suspended_at=NULL, suspension_reason=NULL, grace_until=NULL,
                   activated_at = IFNULL(activated_at, NOW())
             WHERE id = ?
        ")->execute([$id]);
        logTenantAdminAction($id, $t['subdomain'], 'activate');

        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('deleteTenant')) {
    /**
     * Permanently destroy one tenant: drop its database, drop its MySQL user,
     * and mark the registry row 'deleted'.
     *
     * THIS IS IRREVERSIBLE. The company's entire ledger, invoices, payroll and
     * documents are gone. There is no undo, and `git revert` does not bring data
     * back — which is why it demands the company name typed exactly.
     *
     * The registry row is KEPT (status='deleted', credentials blanked) rather
     * than removed, so the subdomain stays claimed and the audit trail still has
     * something to point at.
     *
     * @param string $typedName  must match company_name exactly (trimmed)
     * @return array{ok:bool, error:?string}
     */
    function deleteTenant(int $id, string $typedName): array
    {
        $t = getTenant($id);
        if (!$t) return ['ok' => false, 'error' => t('Tenant not found.')];

        if ($t['status'] === 'deleted') {
            return ['ok' => false, 'error' => t('This tenant has already been deleted.')];
        }

        // Typed confirmation, matching the destructive-action pattern used
        // elsewhere in this codebase. Compared case-sensitively after trimming:
        // a near-miss should stop, not proceed.
        if (trim($typedName) !== trim((string)$t['company_name'])) {
            logTenantAdminAction($id, $t['subdomain'], 'delete_refused', 'confirmation text did not match');
            return ['ok' => false, 'error' => t('The company name you typed does not match. Nothing was deleted.')];
        }

        // Names come from the tenant's OWN stored columns — never computed from
        // the id and never pattern-matched — so this cannot reach another
        // tenant's database even if the registry were inconsistent.
        $problems = destroyTenantResources($t['db_name'] ?: null, $t['db_username'] ?: null);

        // The row is updated even if a drop failed: the tenant is out of service
        // either way, and leaving it 'active' would be a lie. The failure is
        // surfaced and logged so an operator can finish the cleanup by hand.
        getControlPdo()->prepare("
            UPDATE tenants
               SET status = 'deleted',
                   suspended_at = IFNULL(suspended_at, NOW()),
                   db_password_encrypted = ''
             WHERE id = ?
        ")->execute([$id]);

        if ($problems) {
            logTenantAdminAction($id, $t['subdomain'], 'delete_partial', implode(' | ', $problems));
            error_log('Tenant delete left debris for ' . $t['subdomain'] . ': ' . implode(' | ', $problems));
            return ['ok' => false, 'error' =>
                strtr(t('The tenant was marked deleted, but some resources could not be removed and need manual cleanup: {0}'), ['{0}' => (implode('; ',$problems))])];
        }

        logTenantAdminAction($id, $t['subdomain'], 'delete',
            'dropped database ' . $t['db_name'] . ' and user ' . $t['db_username']);

        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('archiveTenant')) {
    /**
     * Close a company's account without destroying anything.
     *
     * The state that was missing. 'suspended' says "we are chasing you" and
     * stays in the operator's working list; 'deleted' destroys the database.
     * A customer who has simply stopped trading, or moved on, needed a third
     * option: locked out, every byte intact, reversible by activateTenant(),
     * and out of the default view so the list shows the business that is
     * actually running.
     *
     * Typed confirmation, like deleteTenant(): this ends service for a real
     * company today, even though nothing is destroyed.
     *
     * @return array{ok:bool, error:?string}
     */
    function archiveTenant(int $id, string $typedName, string $reason = ''): array
    {
        $t = getTenant($id);
        if (!$t) return ['ok' => false, 'error' => t('Tenant not found.')];
        if ($t['status'] === 'deleted') {
            return ['ok' => false, 'error' => t('This tenant has been deleted. There is nothing left to archive.')];
        }
        if ($t['status'] === 'archived') {
            return ['ok' => true, 'error' => null];   // already there; not an error
        }
        if (trim($typedName) !== trim((string)$t['company_name'])) {
            logTenantAdminAction($id, $t['subdomain'], 'archive_refused', 'confirmation text did not match');
            return ['ok' => false, 'error' => t('The company name you typed does not match. Nothing was changed.')];
        }

        getControlPdo()->prepare("
            UPDATE tenants
               SET status = 'archived',
                   suspended_at = IFNULL(suspended_at, NOW()),
                   suspension_reason = 'manual'
             WHERE id = ?
        ")->execute([$id]);
        logTenantAdminAction($id, $t['subdomain'], 'archive', $reason !== '' ? $reason : null);

        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('releaseTenantSubdomain')) {
    /**
     * Give a closed company's web address back, without losing its history.
     *
     * The registry deliberately keeps `subdomain` UNIQUE even for deleted
     * tenants, "so a new signup cannot inherit a dead company's address" —
     * which is right by default: old emails, bookmarks and printed documents
     * keep pointing there, and handing that traffic to a different business is
     * a data leak waiting to happen. But it also means a name is burned
     * forever, including names lost to a typo or a test account.
     *
     * So it stays reserved unless an operator explicitly asks, and the original
     * is freed by renaming the tombstone rather than removing it: the row, its
     * audit trail and its history all survive under `name~released~<id>`.
     *
     * Only for a tenant that is already closed — releasing a live company's
     * address would let someone else claim the name it is still being served on.
     *
     * @return array{ok:bool, error:?string, released:?string}
     */
    function releaseTenantSubdomain(int $id, string $typedName): array
    {
        $t = getTenant($id);
        if (!$t) return ['ok' => false, 'error' => t('Tenant not found.'), 'released' => null];

        if (!in_array($t['status'], ['deleted', 'archived'], true)) {
            return ['ok' => false, 'released' => null, 'error' =>
                t('Only a closed or archived company\'s address can be released. Delete or archive this tenant first.')];
        }
        if (strpos((string)$t['subdomain'], '~released~') !== false) {
            return ['ok' => false, 'error' => t('This address has already been released.'), 'released' => null];
        }
        if (trim($typedName) !== trim((string)$t['company_name'])) {
            logTenantAdminAction($id, $t['subdomain'], 'release_subdomain_refused', 'confirmation text did not match');
            return ['ok' => false, 'released' => null,
                    'error' => t('The company name you typed does not match. Nothing was changed.')];
        }

        $original = (string)$t['subdomain'];
        // Longer than the 63-character column would allow for a maximal
        // subdomain, so truncate the original part rather than the marker.
        $tomb = substr($original, 0, 40) . '~released~' . $id;

        try {
            getControlPdo()->prepare("UPDATE tenants SET subdomain = ? WHERE id = ?")->execute([$tomb, $id]);
        } catch (Throwable $e) {
            error_log('releaseTenantSubdomain(' . $id . '): ' . $e->getMessage());
            return ['ok' => false, 'error' => t('The address could not be released.'), 'released' => null];
        }

        logTenantAdminAction($id, $original, 'release_subdomain',
            $original . ' is now available again; this row kept as ' . $tomb);

        return ['ok' => true, 'error' => null, 'released' => $original];
    }
}

if (!function_exists('purgeTenant')) {
    /**
     * Remove a closed company's registry row for good.
     *
     * deleteTenant() destroys the database but keeps the row as a tombstone,
     * which is correct right after a deletion — an operator needs to see that
     * it happened. It is wrong forever: the live panel reached 8 closed rows
     * out of 11, so the list stopped being a picture of the business.
     *
     * Only a tenant whose database is already gone may be purged. There is no
     * path here that destroys data: destroyTenantResources() has to have run
     * first, through deleteTenant(), which has its own typed confirmation.
     * Purge is strictly about the registry.
     *
     * What survives: `tenant_admin_log` and `tenant_provisioning_log`. Both
     * hold tenant_id with NO foreign key — deliberately, per the control-DB
     * schema's own note — so the record of what was done, and why, outlives
     * the row. A final entry is written BEFORE the delete so the purge itself
     * is in that history.
     *
     * Side effect the caller must warn about: with the row gone the subdomain
     * becomes available again. See releaseTenantSubdomain() for why that is
     * not free.
     *
     * @return array{ok:bool, error:?string}
     */
    function purgeTenant(int $id, string $typedName): array
    {
        $t = getTenant($id);
        if (!$t) return ['ok' => false, 'error' => t('Tenant not found.')];

        if ($t['status'] !== 'deleted') {
            return ['ok' => false, 'error' =>
                t('Only a deleted tenant can be purged. Delete this tenant first — that is the step that destroys its database, and it cannot be skipped.')];
        }
        if (trim($typedName) !== trim((string)$t['company_name'])) {
            logTenantAdminAction($id, $t['subdomain'], 'purge_refused', 'confirmation text did not match');
            return ['ok' => false, 'error' => t('The company name you typed does not match. Nothing was removed.')];
        }

        // Written first: after the next statement there is no row to hang a
        // log entry off, and this is the entry that explains where it went.
        logTenantAdminAction($id, $t['subdomain'], 'purge',
            'registry row removed for ' . $t['company_name']
          . ' (database ' . ($t['db_name'] ?: '?') . ' was already destroyed); '
          . 'subdomain ' . $t['subdomain'] . ' is available again');

        try {
            getControlPdo()->prepare("DELETE FROM tenants WHERE id = ? AND status = 'deleted'")
                ->execute([$id]);
        } catch (Throwable $e) {
            error_log('purgeTenant(' . $id . '): ' . $e->getMessage());
            return ['ok' => false, 'error' => t('The registry row could not be removed.')];
        }

        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('tenantAdminLog')) {
    /** Recent lifecycle actions, newest first. */
    function tenantAdminLog(?int $tenantId = null, int $limit = 50): array
    {
        $limit = max(1, min(500, $limit));
        if ($tenantId !== null) {
            $st = getControlPdo()->prepare(
                "SELECT * FROM tenant_admin_log WHERE tenant_id = ? ORDER BY id DESC LIMIT $limit"
            );
            $st->execute([$tenantId]);
        } else {
            $st = getControlPdo()->query("SELECT * FROM tenant_admin_log ORDER BY id DESC LIMIT $limit");
        }
        return $st->fetchAll();
    }
}

if (!function_exists('tenantFeatureMatrix')) {
    /**
     * Every switchable feature with this tenant's effective state and, crucially,
     * WHY it is in that state.
     *
     * The panel shows the reason because "off" has three different causes and an
     * operator staring at a switch needs to know which one they are looking at:
     * the platform removed it for everyone, this tenant was explicitly denied it,
     * or it simply defaults off and nobody has said otherwise.
     *
     * Reads the control database only — like every other function in this file,
     * it never opens the tenant's own database.
     */
    function tenantFeatureMatrix(int $tenantId): array
    {
        $st = getControlPdo()->prepare("
            SELECT f.feature_key, f.label, f.description, f.is_available, f.default_enabled,
                   f.sort_order, tf.is_enabled
            FROM features f
            LEFT JOIN tenant_features tf
                   ON tf.feature_key = f.feature_key AND tf.tenant_id = ?
            ORDER BY f.sort_order, f.feature_key
        ");
        $st->execute([$tenantId]);

        $out = [];
        foreach ($st->fetchAll() as $r) {
            $available = (int)$r['is_available'] === 1;
            $default   = (int)$r['default_enabled'] === 1;
            $override  = $r['is_enabled'] === null ? null : ((int)$r['is_enabled'] === 1);
            $effective = $available && ($override ?? $default);

            if (!$available)             { $reason = t('Removed platform-wide'); }
            elseif ($override === true)  { $reason = t('Granted to this tenant'); }
            elseif ($override === false) { $reason = t('Denied to this tenant'); }
            else                         { $reason = $default ? t('On by default') : t('Off by default'); }

            $out[] = [
                'key'             => (string)$r['feature_key'],
                'label'           => (string)$r['label'],
                'description'     => $r['description'] !== null ? (string)$r['description'] : null,
                'available'       => $available,
                'default_enabled' => $default,
                'override'        => $override,
                'effective'       => $effective,
                'reason'          => $reason,
            ];
        }
        return $out;
    }
}

if (!function_exists('setTenantFeatures')) {
    /**
     * Write this tenant's feature overrides.
     *
     * $desired maps feature_key => bool. A key whose requested state already
     * equals the platform default has its override row DELETED rather than
     * written: absence of a row means "follow the default", so a tenant left at
     * the defaults keeps following them if those defaults later change. Writing
     * a redundant row would silently pin them.
     *
     * Dependency-aware (tenant_module_control_plan.md, Phase A — see
     * core/feature_registry.php's `depends_on` graph):
     *   - Enabling a feature auto-enables everything it `depends_on`, even if
     *     the caller never mentioned that key, so a tenant can never end up
     *     with e.g. Sales on and Warehouses off — a state where Sales' own
     *     create-flow cannot work at all.
     *   - Explicitly disabling a feature that some OTHER feature — remaining
     *     or about-to-be enabled in this SAME call — still depends on is
     *     REJECTED (whole call, nothing written), naming the dependents, so a
     *     broken combination is never silently produced OR silently
     *     overridden. Fixed BEFORE calling this: the caller decides whether to
     *     also disable the dependent, not this function.
     *
     * Only keys that actually changed are logged, so the audit trail records
     * decisions rather than every time someone opened the panel and hit Save.
     *
     * @return array{ok:bool, error:?string, changed:int}
     */
    function setTenantFeatures(int $tenantId, array $desired): array
    {
        $t = getTenant($tenantId);
        if (!$t) return ['ok' => false, 'error' => t('Tenant not found.'), 'changed' => 0];
        if ($t['status'] === 'deleted') {
            return ['ok' => false, 'error' => t('This tenant has been deleted.'), 'changed' => 0];
        }

        $pdo     = getControlPdo();
        $current = [];
        foreach (tenantFeatureMatrix($tenantId) as $row) $current[$row['key']] = $row;

        // Raw target state: current effective values, overlaid with this
        // call's explicit asks. Unknown keys ignored here too — never invent one.
        $finalWant = [];
        foreach ($current as $key => $row) $finalWant[$key] = $row['effective'];
        $explicitFalse = [];
        foreach ($desired as $key => $want) {
            $key = (string)$key;
            if (!isset($current[$key])) continue;
            $finalWant[$key] = (bool)$want;
            if ($want === false) $explicitFalse[] = $key;
        }

        // Reject BEFORE writing anything: an explicit "turn this off" that
        // would leave some other true-in-this-call feature unable to work.
        foreach ($explicitFalse as $key) {
            $brokenDependents = array_values(array_intersect(
                featureAllDependents($key),
                array_keys(array_filter($finalWant))
            ));
            if ($brokenDependents) {
                $registry = bmsFeatureRegistry();
                $names = array_map(fn($k) => $registry[$k]['label'] ?? $k, $brokenDependents);
                $label = $registry[$key]['label'] ?? $key;
                return [
                    'ok' => false,
                    'error' => strtr(t('Cannot disable {0} — {1} still {2} on it. Disable {3} first, or keep {4} on.'), ['{0}' => $label, '{1}' => (implode(', ',$names)), '{2}' => ((count($names)===1?'depends':'depend')), '{3}' => ((count($names)===1?'it':'those')), '{4}' => $label]),
                    'changed' => 0,
                ];
            }
        }

        // Auto-include: anything left true must have every dependency true too.
        $closedTrue = featureDependencyClosure(array_keys(array_filter($finalWant)));
        $closureAdditions = array_diff($closedTrue, array_keys(array_filter($finalWant)));
        foreach ($closedTrue as $key) $finalWant[$key] = true;

        // Only touch rows this call actually decided something about: what the
        // caller explicitly asked for, plus whatever the closure silently added.
        $toWrite = array_unique(array_merge(
            array_map('strval', array_keys($desired)),
            $closureAdditions
        ));

        $enabled  = [];
        $disabled = [];

        foreach ($toWrite as $key) {
            if (!isset($current[$key])) continue;      // unknown key — ignore, never invent one
            $want = $finalWant[$key];
            $row  = $current[$key];
            $was  = $row['effective'];                 // effective state BEFORE this change

            if ($want === $row['default_enabled']) {
                $pdo->prepare("DELETE FROM tenant_features WHERE tenant_id = ? AND feature_key = ?")
                    ->execute([$tenantId, $key]);
            } else {
                $pdo->prepare("
                    INSERT INTO tenant_features (tenant_id, feature_key, is_enabled, updated_by)
                    VALUES (?,?,?,?)
                    ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled),
                                            updated_by = VALUES(updated_by),
                                            updated_at = CURRENT_TIMESTAMP
                ")->execute([$tenantId, $key, $want ? 1 : 0, currentSuperadmin()['id'] ?? null]);
            }

            // A platform-removed feature cannot become effective, whatever we wrote.
            $nowEffective = $row['available'] && $want;
            if ($nowEffective !== $was) {
                if ($nowEffective) { $enabled[] = $key; } else { $disabled[] = $key; }
            }
        }

        $changed = count($enabled) + count($disabled);
        if ($changed > 0) {
            $detail = trim(
                ($enabled  ? 'enabled: '  . implode(',', $enabled)  . ' ' : '') .
                ($disabled ? 'disabled: ' . implode(',', $disabled)       : '')
            );
            if ($closureAdditions) $detail .= ' (auto-included dependency: ' . implode(',', $closureAdditions) . ')';
            logTenantAdminAction($tenantId, $t['subdomain'], 'update_features', $detail);
        }

        return ['ok' => true, 'error' => null, 'changed' => $changed];
    }
}

if (!function_exists('platformFeatures')) {
    /**
     * The platform-wide catalogue, with how many live tenants each feature is
     * currently effective for — so removing one states the blast radius instead
     * of leaving the operator to guess.
     */
    function platformFeatures(): array
    {
        $pdo  = getControlPdo();
        $live = (int)$pdo->query("SELECT COUNT(*) FROM tenants WHERE status IN ('active','trial')")
                         ->fetchColumn();

        $rows = $pdo->query("
            SELECT f.feature_key, f.label, f.description, f.is_available, f.default_enabled, f.sort_order,
                   (SELECT COUNT(*) FROM tenant_features tf
                     JOIN tenants t ON t.id = tf.tenant_id AND t.status IN ('active','trial')
                    WHERE tf.feature_key = f.feature_key AND tf.is_enabled = 1) AS explicit_on,
                   (SELECT COUNT(*) FROM tenant_features tf
                     JOIN tenants t ON t.id = tf.tenant_id AND t.status IN ('active','trial')
                    WHERE tf.feature_key = f.feature_key AND tf.is_enabled = 0) AS explicit_off
            FROM features f
            ORDER BY f.sort_order, f.feature_key
        ")->fetchAll();

        foreach ($rows as &$r) {
            $on  = (int)$r['explicit_on'];
            $off = (int)$r['explicit_off'];
            // Tenants with no row follow the default; the rest are counted above.
            $r['tenants_using'] = (int)$r['is_available'] === 0
                ? 0
                : ($on + ((int)$r['default_enabled'] === 1 ? max(0, $live - $on - $off) : 0));
            $r['tenants_live']  = $live;
        }
        unset($r);

        return $rows;
    }
}

if (!function_exists('setPlatformFeature')) {
    /**
     * Change one feature platform-wide.
     *
     * `is_available = 0` removes it for EVERY tenant regardless of that tenant's
     * own override — that asymmetry is the whole reason the column exists, and
     * tenantFeatureMatrix() reports it as the reason so nobody has to work out
     * why a tenant's own "on" is not taking effect.
     *
     * @return array{ok:bool, error:?string}
     */
    function setPlatformFeature(string $featureKey, ?bool $available, ?bool $defaultEnabled): array
    {
        $pdo = getControlPdo();
        $st  = $pdo->prepare("SELECT feature_key, label, is_available, default_enabled FROM features WHERE feature_key = ?");
        $st->execute([$featureKey]);
        $row = $st->fetch();
        if (!$row) return ['ok' => false, 'error' => t('No such feature.')];

        $newAvail   = $available      === null ? (int)$row['is_available']    : ($available ? 1 : 0);
        $newDefault = $defaultEnabled === null ? (int)$row['default_enabled'] : ($defaultEnabled ? 1 : 0);

        if ($newAvail === (int)$row['is_available'] && $newDefault === (int)$row['default_enabled']) {
            return ['ok' => true, 'error' => null];   // nothing to do, nothing to log
        }

        $pdo->prepare("UPDATE features SET is_available = ?, default_enabled = ? WHERE feature_key = ?")
            ->execute([$newAvail, $newDefault, $featureKey]);

        $bits = [];
        if ($newAvail !== (int)$row['is_available']) {
            $bits[] = $newAvail ? 'restored platform-wide' : t('REMOVED platform-wide');
        }
        if ($newDefault !== (int)$row['default_enabled']) {
            $bits[] = 'new-tenant default ' . ($newDefault ? 'on' : 'off');
        }

        // tenant_id null: a platform decision, not an action against one company.
        logTenantAdminAction(null, null, 'platform_feature', $featureKey . ': ' . implode('; ', $bits));

        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('setTenantQuotas')) {
    /**
     * Set (or clear) one tenant's seat and storage limits.
     *
     * $maxUsers / $maxStorageMb: null = unlimited. Only genuinely changed
     * values are logged, matching setTenantFeatures()'s discipline — an
     * operator opening this panel and clicking Save with nothing changed
     * writes no audit noise.
     *
     * @return array{ok:bool, error:?string, changed:bool}
     */
    function setTenantQuotas(int $tenantId, ?int $maxUsers, ?int $maxStorageMb): array
    {
        $t = getTenant($tenantId);
        if (!$t) return ['ok' => false, 'error' => t('Tenant not found.'), 'changed' => false];
        if ($t['status'] === 'deleted') {
            return ['ok' => false, 'error' => t('This tenant has been deleted.'), 'changed' => false];
        }

        if ($maxUsers !== null && $maxUsers < 1) {
            return ['ok' => false, 'error' => t('The user limit must be at least 1, or left blank for unlimited.'), 'changed' => false];
        }
        if ($maxStorageMb !== null && $maxStorageMb < 1) {
            return ['ok' => false, 'error' => t('The storage limit must be at least 1 MB, or left blank for unlimited.'), 'changed' => false];
        }

        $before = $t['max_users'] === null ? 'unlimited' : (string)$t['max_users'];
        $beforeStorage = $t['max_storage_mb'] === null ? 'unlimited' : (string)$t['max_storage_mb'] . 'MB';
        $after = $maxUsers === null ? 'unlimited' : (string)$maxUsers;
        $afterStorage = $maxStorageMb === null ? 'unlimited' : (string)$maxStorageMb . 'MB';

        $changed = ($before !== $after) || ($beforeStorage !== $afterStorage);

        getControlPdo()->prepare("UPDATE tenants SET max_users = ?, max_storage_mb = ? WHERE id = ?")
            ->execute([$maxUsers, $maxStorageMb, $tenantId]);

        if ($changed) {
            logTenantAdminAction($tenantId, $t['subdomain'], 'update_quotas',
                "users: {$before} -> {$after}; storage: {$beforeStorage} -> {$afterStorage}");
        }

        return ['ok' => true, 'error' => null, 'changed' => $changed];
    }
}

if (!function_exists('operatorTenantLoginUrl')) {
    /** Absolute sign-in URL for a tenant's own subdomain. */
    function operatorTenantLoginUrl(string $subdomain): string
    {
        $base   = function_exists('tenantBaseDomain') ? (tenantBaseDomain() ?? '') : '';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return $scheme . '://' . $subdomain . ($base !== '' ? '.' . $base : '') . '/login';
    }
}

if (!function_exists('createTenantAsOperator')) {
    /**
     * Register a company from the superadmin panel.
     *
     * @param array $in company_name, subdomain, owner_email, owner_password,
     *                  owner_password_confirm, owner_first_name, owner_last_name, status
     * @return array{ok:bool, error:?string, tenant_id:?int, subdomain:?string, login_url:?string}
     *
     * WHY THIS IS NOT registerTenant(). The public signup path in
     * core/tenant_registration.php layers three anti-abuse controls on top of
     * provisioning: a honeypot field, a 3-per-IP-per-hour throttle, and the
     * selfRegistrationOpen() master switch. Every one of them is wrong here:
     *
     *   - an authenticated platform operator is not a bot,
     *   - an operator onboarding several customers in one sitting would trip the
     *     throttle and be locked out of their own panel, and
     *   - an operator must still be able to create companies when public signup
     *     is deliberately switched OFF — which is precisely when this page earns
     *     its keep.
     *
     * What it does NOT relax is validation. Every rule registerTenant() applies
     * to a member of the public — name, subdomain format, reserved labels,
     * availability, email, password strength and confirmation — applies here
     * identically, because those rules protect the platform's own integrity, not
     * just its front door.
     *
     * Provisioning itself is provisionTenant(), unchanged and shared. A second
     * provisioning implementation would drift from the first, and the one that
     * drifts is always the one that creates a subtly broken tenant.
     */
    function createTenantAsOperator(array $in): array
    {
        $fail = function (string $msg): array {
            return ['ok' => false, 'error' => $msg, 'tenant_id' => null, 'subdomain' => null, 'login_url' => null];
        };

        $company = trim((string)($in['company_name'] ?? ''));
        $sub     = strtolower(trim((string)($in['subdomain'] ?? '')));
        $email   = strtolower(trim((string)($in['owner_email'] ?? '')));
        $pw      = (string)($in['owner_password'] ?? '');
        $confirm = (string)($in['owner_password_confirm'] ?? $pw);
        $status  = (string)($in['status'] ?? 'active');

        if ($company === '' || mb_strlen($company) < 2) {
            return $fail('Please enter the company name.');
        }
        if ($err = tenantSubdomainError($sub)) {
            return $fail($err);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $fail('Please enter a valid owner email address.');
        }
        // Same rule as public signup — see superadminPasswordError()'s note on
        // why this codebase keeps one password rule, not several.
        if ($err = superadminPasswordError($pw, $confirm)) {
            return $fail($err);
        }
        if (!in_array($status, ['active', 'trial'], true)) {
            return $fail('Choose whether the account starts active or on trial.');
        }
        if (!tenantSubdomainAvailable($sub)) {
            return $fail('That subdomain is already taken. Please choose another.');
        }

        // Validated BEFORE provisioning (which takes up to a minute and builds a
        // real database) so a bad plan_id fails fast rather than after the fact.
        // Guarded by function_exists so this file keeps working stand-alone if
        // core/plans.php (Phase C of the entitlement work) is ever reverted —
        // the caller just never gets the option to pass one.
        $planId = null;
        if (!empty($in['plan_id']) && function_exists('getPlan')) {
            $planId = (int)$in['plan_id'];
            $plan   = getPlan($planId);
            if (!$plan) return $fail('The selected starting plan no longer exists.');
            if (!$plan['is_active']) return $fail('The selected starting plan has been retired.');
        }

        $r = provisionTenant($company, $sub, $email, $pw, [
            'status'           => $status,
            'owner_first_name' => trim((string)($in['owner_first_name'] ?? '')),
            'owner_last_name'  => trim((string)($in['owner_last_name'] ?? '')),
            'owner_phone'      => trim((string)($in['owner_phone']      ?? '')),
            // The owner's own address, for password recovery. Distinct from the
            // 'email' option further down, which is the COMPANY profile address
            // and is often a different person entirely.
            'owner_contact_email' => $email,
            // The operator just typed this owner's password, so they know it.
            // The owner is made to replace it before they can use anything.
            'force_password_change' => true,
            'country'          => trim((string)($in['country']          ?? '')),
            'industry'         => trim((string)($in['industry']         ?? '')),
            'company_size'     => trim((string)($in['company_size']     ?? '')),
            'trial_ends_at'    => trim((string)($in['trial_ends_at']    ?? '')),
            // Optional company profile fields — passed straight through to
            // seedTenantCompanyProfile(); each is silently skipped when blank.
            'phone'   => trim((string)($in['phone']   ?? '')),
            'email'   => trim((string)($in['email']   ?? '')),
            'address' => trim((string)($in['address'] ?? '')),
            'website' => trim((string)($in['website'] ?? '')),
            'tin'     => trim((string)($in['tin']     ?? '')),
            'vrn'     => trim((string)($in['vrn']     ?? '')),
        ]);

        if (!$r['ok']) {
            // provisionTenant() is all-or-nothing: there is no orphaned database,
            // MySQL user or registry row to clean up here.
            logTenantAdminAction(null, $sub, 'create_failed', substr((string)$r['error'], 0, 500));
            return $fail((string)($r['error'] ?? t('The company could not be created.')));
        }

        // Apply the chosen starting plan atomically, right here — not a
        // separate step the operator has to remember on tenant_view.php
        // afterward, closing the window where a new company briefly has every
        // module on regardless of what was actually agreed (tenant_module_
        // control_plan.md, Phase B). A plan failure here does NOT roll back
        // the tenant itself (provisionTenant() already succeeded and the owner
        // can sign in); it just means the default "everything on" state
        // stands, exactly as if no plan had been chosen, and the log below
        // records it so an operator can see it happened and finish manually.
        if ($planId !== null && function_exists('applyPlanToTenant')) {
            $ar = applyPlanToTenant((int)$r['tenant_id'], $planId);
            if (!$ar['ok']) {
                error_log('createTenantAsOperator: plan apply failed for tenant ' . $r['tenant_id'] . ': ' . $ar['error']);
            }
        }

        // Optional billing data — update after provisioning (best-effort; non-fatal)
        $billingCycle  = in_array($in['billing_cycle'] ?? '', ['monthly','annual'], true) ? $in['billing_cycle'] : null;
        $billingAmount = isset($in['billing_amount_tzs']) && (string)$in['billing_amount_tzs'] !== ''
                         ? (int)$in['billing_amount_tzs'] : null;
        $paymentStatus = in_array($in['payment_status'] ?? '', ['none','current','pending','overdue'], true)
                         ? $in['payment_status'] : null;
        if ($billingCycle !== null || $billingAmount !== null || $paymentStatus !== null) {
            try {
                getControlPdo()->prepare(
                    "UPDATE tenants SET billing_cycle=?, billing_amount_tzs=?, payment_status=? WHERE id=?"
                )->execute([$billingCycle, $billingAmount, $paymentStatus ?? 'none', (int)$r['tenant_id']]);
            } catch (Throwable $__be) {
                error_log('createTenantAsOperator: billing update failed for tenant ' . $r['tenant_id'] . ': ' . $__be->getMessage());
            }
        }

        logTenantAdminAction((int)$r['tenant_id'], $sub, 'create',
            'Created from the superadmin panel for ' . $email . ' (status: ' . $status . ')'
            . ($planId !== null ? ' with starting plan #' . $planId : ''));

        return [
            'ok'        => true,
            'error'     => null,
            'tenant_id' => (int)$r['tenant_id'],
            'subdomain' => $sub,
            // Computed here rather than calling tenantLoginUrl(), which lives in
            // the PUBLIC registration module: the admin module should not have to
            // load the public signup flow just to format a URL.
            'login_url' => operatorTenantLoginUrl($sub),
        ];
    }
}

if (!function_exists('tenantUserDirectory')) {
    /**
     * A read-only directory of one tenant's staff accounts: who they are,
     * whether they're active, and when they last signed in. Nothing else.
     *
     * A SECOND deliberate, narrow exception to "the superadmin panel never
     * opens a tenant's own database" — same shape and same justification as
     * core/tenant_quotas.php's tenantUsageSnapshotFor(), which this function
     * deliberately does NOT share a connection-opening helper with. Factoring
     * that into a shared "open any tenant's DB" utility would make the
     * exception MORE available platform-wide than it is today — exactly what
     * that file's own docblock argues against ("kept as narrow as the
     * invariant it bends allows... easy to find, audit, and — if it is ever
     * misused — remove"). Two small, independently-auditable, side-by-side
     * exceptions are safer than one shared gateway future code could lean on
     * for something broader.
     *
     * Called ON DEMAND from one explicit action
     * (actions/superadmin_tenant_users.php), never automatically on
     * tenant_view.php's normal page load — same discipline as usage snapshots.
     *
     * Returns ONLY: id, name, USERNAME, email, phone, role, admin flag, active
     * flag, last login, created date. Never a password hash, avatar, or
     * anything from any other table — this is an account directory, not a
     * window into the tenant's business data.
     *
     * WHY username AND phone ARE HERE. They were selected and then dropped on
     * the way out, which made the single most common support call unanswerable:
     * an admin rings up saying "I cannot remember my username", and the panel —
     * the one place that can see their account — could not tell them. phone is
     * the number the operator calls to verify who they are speaking to before
     * doing anything about it. Both are contact/identity fields the operator
     * already holds in the control database for the owner; showing them for the
     * tenant's other accounts does not widen what the panel can see into the
     * business itself.
     *
     * has_recovery_email is computed here rather than left to the caller so the
     * panel can warn that an admin is one forgotten password away from being
     * locked out for good, BEFORE it happens — see accountsWithoutRecoveryContact().
     *
     * @return array<int,array{user_id:int,name:string,username:string,email:string,phone:string,role:string,is_admin:bool,is_active:bool,has_recovery_email:bool,last_login:?string,last_login_via:?string,app_last_used:?string,app_device:?string,created_at:?string}>|null
     */
    function tenantUserDirectory(int $tenantId): ?array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return null;

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return null;

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );
            // Same clock the app writes with (tenant_bootstrap), so the app's
            // TIMESTAMP columns compare correctly with users.last_login.
            $tPdo->exec("SET time_zone = '+03:00'");

            // Flutter app use per user: newest sign-in, last request, device.
            $app = [];
            try {
                foreach ($tPdo->query("
                    SELECT mt.user_id, mt.device_name, mt.created_at AS signed_in,
                           COALESCE(mt.last_used_at, mt.created_at) AS used
                    FROM mobile_tokens mt
                    ORDER BY COALESCE(mt.last_used_at, mt.created_at) DESC
                ") as $m) {
                    $uid = (int)$m['user_id'];
                    if (!isset($app[$uid])) {
                        $app[$uid] = ['used' => (string)$m['used'], 'device' => (string)$m['device_name'], 'signed_in' => (string)$m['signed_in']];
                    } elseif ((string)$m['signed_in'] > $app[$uid]['signed_in']) {
                        $app[$uid]['signed_in'] = (string)$m['signed_in'];
                    }
                }
            } catch (Throwable $e) { /* no mobile_tokens table on this company */ }

            $rows = $tPdo->query("
                SELECT user_id, first_name, last_name, username, email, phone,
                       COALESCE(NULLIF(role, ''), user_role) AS role,
                       is_admin, is_active, last_login, created_at
                FROM users
                ORDER BY is_admin DESC, is_active DESC, first_name, last_name
                LIMIT 500
            ")->fetchAll(PDO::FETCH_ASSOC);

            $out = [];
            foreach ($rows as $r) {
                $name  = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
                $email = trim((string)($r['email'] ?? ''));
                $out[] = [
                    'user_id'    => (int)$r['user_id'],
                    'name'       => $name !== '' ? $name : (string)$r['username'],
                    'username'   => (string)($r['username'] ?? ''),
                    'email'      => $email,
                    'phone'      => (string)($r['phone'] ?? ''),
                    'role'       => (string)($r['role'] ?? ''),
                    'is_admin'   => (bool)$r['is_admin'],
                    'is_active'  => (bool)$r['is_active'],
                    // An active admin with no address cannot use "Forgot
                    // password?" at all. The panel turns this into a warning.
                    'has_recovery_email' => $email !== '',
                    'last_login' => $r['last_login'] !== null ? (string)$r['last_login'] : null,
                    // Where that last sign-in happened: the app stamps last_login
                    // in the same second it issues the token (api/mobile/login.php).
                    'last_login_via' => $r['last_login'] === null ? null
                        : (isset($app[(int)$r['user_id']])
                           && abs(strtotime((string)$r['last_login']) - strtotime($app[(int)$r['user_id']]['signed_in'])) <= 60
                           ? 'app' : 'web'),
                    'app_last_used' => $app[(int)$r['user_id']]['used'] ?? null,
                    'app_device'    => $app[(int)$r['user_id']]['device'] ?? null,
                    'created_at' => $r['created_at'] !== null ? (string)$r['created_at'] : null,
                ];
            }
            return $out;
        } catch (Throwable $e) {
            error_log('tenantUserDirectory(' . $tenantId . '): ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('tenantOperationalSnapshot')) {
    /**
     * A SIXTH deliberate, narrow exception to "the superadmin panel never
     * opens a tenant's own database" — same shape as tenantUserDirectory()
     * just above. One connection, two cheap COUNT(*) reads: how many active
     * shops/warehouses this tenant has, and a rough "how big is this tenant"
     * signal (products/customers/invoices row counts). Support/supervision
     * triage only, same as the Users card — never a substitute for the
     * tenant's own reports, and never anything from journal_entries or any
     * other financial table (see .claude/reporting-source.md — those figures
     * belong to the one-ledger reporting engine, not a superadmin side panel).
     *
     * @return array{shops:int,records:array{products:int,customers:int,invoices:int}}|null
     *   null if the tenant/DB can't be reached.
     */
    function tenantOperationalSnapshot(int $tenantId): ?array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return null;

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return null;

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );

            $shops = (int)$tPdo->query("SELECT COUNT(*) FROM warehouses WHERE status = 'active'")->fetchColumn();

            // Non-voided POS receipts (all plans that have Smart POS).
            $receipts = 0;
            try {
                $receipts = (int)$tPdo->query("SELECT COUNT(*) FROM pos_sales WHERE sale_status != 'voided'")->fetchColumn();
            } catch (Throwable $e) { /* table absent on very old installs */ }

            // Active sales invoices (Smart BMS only; 0 for Smart POS tenants).
            $invCount = 0;
            try {
                $invCount = (int)$tPdo->query("SELECT COUNT(*) FROM invoices WHERE status NOT IN ('cancelled','deleted','void')")->fetchColumn();
            } catch (Throwable $e) { /* invoices module not present */ }

            return [
                'shops'   => $shops,
                'records' => [
                    'products'  => (int)$tPdo->query("SELECT COUNT(*) FROM products")->fetchColumn(),
                    'customers' => (int)$tPdo->query("SELECT COUNT(*) FROM customers WHERE status != 'deleted'")->fetchColumn(),
                    'invoices'  => $receipts + $invCount,
                ],
            ];
        } catch (Throwable $e) {
            error_log('tenantOperationalSnapshot(' . $tenantId . '): ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('tenantMigrationHealth')) {
    /**
     * Pass/fail summary of this tenant's own rows in the control DB's
     * `tenant_migration_log` (written by core/tenant_migration_runner.php on
     * every deploy). Unlike tenantUserDirectory()/tenantOperationalSnapshot()
     * above, this NEVER opens the tenant's own database — tenant_migration_log
     * lives entirely in the control DB, so this is a plain read, safe to run
     * on every normal page load (same as tenantAdminLog()), not gated behind
     * an explicit on-demand click.
     *
     * @return array{total:int,failed:int,last_failure:?array{migration_name:string,message:?string,created_at:string}}
     */
    function tenantMigrationHealth(int $tenantId): array
    {
        $out = ['total' => 0, 'failed' => 0, 'last_failure' => null, 'last_resolved' => null];
        try {
            $st = getControlPdo()->prepare("
                SELECT id, migration_name, status, message, created_at
                FROM tenant_migration_log WHERE tenant_id = ? ORDER BY id ASC
            ");
            $st->execute([$tenantId]);
            $events = $st->fetchAll(PDO::FETCH_ASSOC);

            // The log is append-only: a failure is still "open" only while it is
            // the LATEST event for that migration (same rule as dashboard.php).
            // '(all)' marks a connection/credential failure, not a file — any
            // later successful event for this tenant means it has recovered.
            $latest = [];
            $applied = [];
            $lastOkId = 0;
            foreach ($events as $e) {
                $latest[$e['migration_name']] = $e;
                if ($e['status'] === 'ok') {
                    $applied[$e['migration_name']] = true;
                    $lastOkId = (int)$e['id'];
                }
            }
            $out['total'] = count($applied);

            $open = [];
            foreach ($latest as $name => $e) {
                if ($e['status'] !== 'failed') continue;
                if ($name === '(all)' && $lastOkId > (int)$e['id']) continue;
                $open[] = $e;
            }
            $out['failed'] = count($open);

            $shape = fn(array $e): array => [
                'migration_name' => (string)$e['migration_name'],
                'message'        => $e['message'] !== null ? (string)$e['message'] : null,
                'created_at'     => (string)$e['created_at'],
            ];
            if ($open) {
                usort($open, fn($a, $b) => (int)$b['id'] <=> (int)$a['id']);
                $out['last_failure'] = $shape($open[0]);
            } else {
                for ($i = count($events) - 1; $i >= 0; $i--) {
                    if ($events[$i]['status'] === 'failed') { $out['last_resolved'] = $shape($events[$i]); break; }
                }
            }
        } catch (Throwable $e) {
            error_log('tenantMigrationHealth(' . $tenantId . '): ' . $e->getMessage());
        }
        return $out;
    }
}

if (!function_exists('tenantPosSimpleModeStatus')) {
    /**
     * A THIRD deliberate, narrow exception to "the superadmin panel never
     * opens a tenant's own database" — same shape and justification as
     * tenantUserDirectory() above and core/tenant_quotas.php::tenantUsageSnapshotFor().
     * Reads exactly one row: that tenant's own copy of the POS Simple Mode
     * setting (core/pos_nav.php::posSimpleModeEnabled() reads the same key,
     * 'pos_simple_mode', from inside the tenant's own request instead).
     *
     * Called on demand from one explicit action
     * (actions/superadmin_tenant_pos_simple_mode.php), never automatically on
     * tenant_view.php's normal page load — same discipline as the Users card.
     *
     * @return array{enabled:bool, locked:bool}|null null if the tenant/DB can't be reached.
     */
    function tenantPosSimpleModeStatus(int $tenantId): ?array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return null;

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return null;

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );

            $st2 = $tPdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'pos_simple_mode'");
            $val = $st2 ? $st2->fetchColumn() : false;

            return [
                'enabled' => ($val === '1'),
                'locked'  => !empty($t['pos_simple_mode_locked']),
            ];
        } catch (Throwable $e) {
            error_log('tenantPosSimpleModeStatus(' . $tenantId . '): ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('setTenantPosSimpleMode')) {
    /**
     * Writes 'pos_simple_mode' into ONE tenant's own database, and the
     * "can this tenant's own admin change it themselves" lock into the
     * control database (tenants.pos_simple_mode_locked — read tenant-side by
     * app/constant/settings/available_modules.php via bmsCurrentTenant(),
     * enforced server-side by api/pos/save_simple_mode.php, not just hidden
     * client-side). Same exception class as tenantPosSimpleModeStatus()
     * above; kept as a separate read/write pair rather than one combined
     * helper, matching this file's existing discipline (see tenantUserDirectory()'s
     * own docblock on why these narrow exceptions are kept small and singular).
     *
     * @return array{ok:bool, error:?string}
     */
    function setTenantPosSimpleMode(int $tenantId, bool $enabled, bool $locked): array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return ['ok' => false, 'error' => t('Tenant not found.')];

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return ['ok' => false, 'error' => t('Could not decrypt tenant credentials.')];

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );
            $tPdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_at)
                VALUES ('pos_simple_mode', ?, NOW())
                ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()
            ")->execute([$enabled ? '1' : '0', $enabled ? '1' : '0']);

            getControlPdo()->prepare("UPDATE tenants SET pos_simple_mode_locked = ? WHERE id = ?")
                ->execute([$locked ? 1 : 0, $tenantId]);

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            error_log('setTenantPosSimpleMode(' . $tenantId . '): ' . $e->getMessage());
            return ['ok' => false, 'error' => t('Could not update this tenant right now.')];
        }
    }
}

if (!function_exists('tenantAdvancedProductStatus')) {
    /**
     * Same narrow "opens a tenant's own database" exception as
     * tenantPosSimpleModeStatus() above, for the "Advanced Product" override
     * (products_simple_pos_plan.md §3): shows the full, non-simplified
     * Product form even on a tenant running Simple POS mode.
     * core/pos_nav.php::advancedProductEnabled() reads the same key,
     * 'pos_advanced_product', from inside the tenant's own request instead.
     *
     * @return array{enabled:bool, locked:bool}|null null if the tenant/DB can't be reached.
     */
    function tenantAdvancedProductStatus(int $tenantId): ?array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return null;

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return null;

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );

            $st2 = $tPdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'pos_advanced_product'");
            $val = $st2 ? $st2->fetchColumn() : false;

            return [
                'enabled' => ($val === '1'),
                'locked'  => !empty($t['pos_advanced_product_locked']),
            ];
        } catch (Throwable $e) {
            error_log('tenantAdvancedProductStatus(' . $tenantId . '): ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('setTenantAdvancedProduct')) {
    /**
     * Writes 'pos_advanced_product' into ONE tenant's own database, and the
     * lock into the control database (tenants.pos_advanced_product_locked) —
     * this is superadmin-only by design, the tenant admin never self-manages
     * it, so $locked is always passed as true by the one caller
     * (actions/superadmin_tenant_advanced_product.php). Kept as a separate
     * read/write pair, matching setTenantPosSimpleMode()'s own discipline.
     *
     * @return array{ok:bool, error:?string}
     */
    function setTenantAdvancedProduct(int $tenantId, bool $enabled, bool $locked): array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return ['ok' => false, 'error' => t('Tenant not found.')];

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return ['ok' => false, 'error' => t('Could not decrypt tenant credentials.')];

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );
            $tPdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_at)
                VALUES ('pos_advanced_product', ?, NOW())
                ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()
            ")->execute([$enabled ? '1' : '0', $enabled ? '1' : '0']);

            getControlPdo()->prepare("UPDATE tenants SET pos_advanced_product_locked = ? WHERE id = ?")
                ->execute([$locked ? 1 : 0, $tenantId]);

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            error_log('setTenantAdvancedProduct(' . $tenantId . '): ' . $e->getMessage());
            return ['ok' => false, 'error' => t('Could not update this tenant right now.')];
        }
    }
}

/**
 * 2026-09-17 — "Advanced Customer" / "Advanced Supplier" overrides, same
 * narrow "opens a tenant's own database" exception and same shape as
 * tenantAdvancedProductStatus()/setTenantAdvancedProduct() above, kept as
 * their own independent pair (not reusing Advanced Product) — a shop may
 * want simple products but still need full supplier records, or vice versa.
 * core/pos_nav.php::advancedCustomerEnabled()/advancedSupplierEnabled() read
 * the same 'pos_advanced_customer'/'pos_advanced_supplier' keys from inside
 * the tenant's own request instead.
 */
if (!function_exists('tenantAdvancedCustomerStatus')) {
    /** @return array{enabled:bool, locked:bool}|null null if the tenant/DB can't be reached. */
    function tenantAdvancedCustomerStatus(int $tenantId): ?array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return null;

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return null;

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );

            $st2 = $tPdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'pos_advanced_customer'");
            $val = $st2 ? $st2->fetchColumn() : false;

            return [
                'enabled' => ($val === '1'),
                'locked'  => !empty($t['pos_advanced_customer_locked']),
            ];
        } catch (Throwable $e) {
            error_log('tenantAdvancedCustomerStatus(' . $tenantId . '): ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('setTenantAdvancedCustomer')) {
    /** @return array{ok:bool, error:?string} */
    function setTenantAdvancedCustomer(int $tenantId, bool $enabled, bool $locked): array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return ['ok' => false, 'error' => t('Tenant not found.')];

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return ['ok' => false, 'error' => t('Could not decrypt tenant credentials.')];

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );
            $tPdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_at)
                VALUES ('pos_advanced_customer', ?, NOW())
                ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()
            ")->execute([$enabled ? '1' : '0', $enabled ? '1' : '0']);

            getControlPdo()->prepare("UPDATE tenants SET pos_advanced_customer_locked = ? WHERE id = ?")
                ->execute([$locked ? 1 : 0, $tenantId]);

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            error_log('setTenantAdvancedCustomer(' . $tenantId . '): ' . $e->getMessage());
            return ['ok' => false, 'error' => t('Could not update this tenant right now.')];
        }
    }
}

if (!function_exists('tenantAdvancedSupplierStatus')) {
    /** @return array{enabled:bool, locked:bool}|null null if the tenant/DB can't be reached. */
    function tenantAdvancedSupplierStatus(int $tenantId): ?array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return null;

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return null;

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );

            $st2 = $tPdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'pos_advanced_supplier'");
            $val = $st2 ? $st2->fetchColumn() : false;

            return [
                'enabled' => ($val === '1'),
                'locked'  => !empty($t['pos_advanced_supplier_locked']),
            ];
        } catch (Throwable $e) {
            error_log('tenantAdvancedSupplierStatus(' . $tenantId . '): ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('setTenantAdvancedSupplier')) {
    /** @return array{ok:bool, error:?string} */
    function setTenantAdvancedSupplier(int $tenantId, bool $enabled, bool $locked): array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return ['ok' => false, 'error' => t('Tenant not found.')];

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return ['ok' => false, 'error' => t('Could not decrypt tenant credentials.')];

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );
            $tPdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_at)
                VALUES ('pos_advanced_supplier', ?, NOW())
                ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()
            ")->execute([$enabled ? '1' : '0', $enabled ? '1' : '0']);

            getControlPdo()->prepare("UPDATE tenants SET pos_advanced_supplier_locked = ? WHERE id = ?")
                ->execute([$locked ? 1 : 0, $tenantId]);

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            error_log('setTenantAdvancedSupplier(' . $tenantId . '): ' . $e->getMessage());
            return ['ok' => false, 'error' => t('Could not update this tenant right now.')];
        }
    }
}

if (!function_exists('tenantSupplierAccessStatus')) {
    /**
     * 2026-09-17 — a DIFFERENT kind of toggle from the pos_advanced_* pair
     * above: those change which FORM renders once a page is already
     * reachable. This one changes REACHABILITY itself — it lets a Simple POS
     * tenant see Suppliers (nav + supplier_details.php + the simplified
     * supplier CRUD, same simplification as Customer's) AND record Supplier
     * Payments against them, without turning on the full Procurement module.
     * See core/feature_registry.php::tenantModuleAllowsPage() for the bypass
     * this setting drives.
     *
     * @return array{enabled:bool, locked:bool}|null null if the tenant/DB can't be reached.
     */
    function tenantSupplierAccessStatus(int $tenantId): ?array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return null;

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return null;

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );

            $st2 = $tPdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'pos_supplier_access'");
            $val = $st2 ? $st2->fetchColumn() : false;

            return [
                'enabled' => ($val === '1'),
                'locked'  => !empty($t['pos_supplier_access_locked']),
            ];
        } catch (Throwable $e) {
            error_log('tenantSupplierAccessStatus(' . $tenantId . '): ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('setTenantSupplierAccess')) {
    /** @return array{ok:bool, error:?string} */
    function setTenantSupplierAccess(int $tenantId, bool $enabled, bool $locked): array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return ['ok' => false, 'error' => t('Tenant not found.')];

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return ['ok' => false, 'error' => t('Could not decrypt tenant credentials.')];

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );
            $tPdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_at)
                VALUES ('pos_supplier_access', ?, NOW())
                ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()
            ")->execute([$enabled ? '1' : '0', $enabled ? '1' : '0']);

            getControlPdo()->prepare("UPDATE tenants SET pos_supplier_access_locked = ? WHERE id = ?")
                ->execute([$locked ? 1 : 0, $tenantId]);

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            error_log('setTenantSupplierAccess(' . $tenantId . '): ' . $e->getMessage());
            return ['ok' => false, 'error' => t('Could not update this tenant right now.')];
        }
    }
}

if (!function_exists('tenantShopModeStatus')) {
    /**
     * A FOURTH deliberate, narrow exception to "the superadmin panel never
     * opens a tenant's own database" — same shape as tenantPosSimpleModeStatus()
     * just above. Reads that tenant's own copy of the 'shop_mode' setting
     * (core/terminology.php::isShopLabel() reads the same key from inside the
     * tenant's own request). No lock column: unlike Simple Mode, this has no
     * tenant-side self-service UI to lock against — superadmin is the only
     * writer there is.
     *
     * @return bool|null null if the tenant/DB can't be reached.
     */
    function tenantShopModeStatus(int $tenantId): ?bool
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return null;

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return null;

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );

            $st2 = $tPdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'shop_mode'");
            $val = $st2 ? $st2->fetchColumn() : false;

            return ($val === '1');
        } catch (Throwable $e) {
            error_log('tenantShopModeStatus(' . $tenantId . '): ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('tenantRestaurantModeShops')) {
    /**
     * Read-only: ONE tenant's active shops whose stored POS Mode is already
     * Restaurant/Hybrid. Shown as a warning before superadmin switches
     * Restaurant POS on (restaurant_plan.md Phase 0.1) — those shops start
     * behaving as restaurant shops the moment the module is on, so the
     * operator should see them first. Same narrow tenant-DB read exception
     * as tenantShopModeStatus() above; never writes.
     *
     * @return array<int, array{warehouse_name:string, pos_mode:string}>|null null if unreachable.
     */
    function tenantRestaurantModeShops(int $tenantId): ?array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return null;

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return null;

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );

            // A tenant whose DB never had the Phase 30 migration has no pos_mode — nothing to warn about.
            if (!$tPdo->query("SHOW COLUMNS FROM warehouses LIKE 'pos_mode'")->fetch()) return [];

            return $tPdo->query("SELECT warehouse_name, pos_mode FROM warehouses
                                  WHERE status = 'active' AND pos_mode IN ('restaurant','hybrid')
                                  ORDER BY warehouse_name")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('tenantRestaurantModeShops(' . $tenantId . '): ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('setTenantShopMode')) {
    /**
     * Writes 'shop_mode' into ONE tenant's own database — an explicit
     * override that forces core/terminology.php::isShopLabel() to show
     * Shop/Duka wording everywhere, independent of the automatic pos+projects
     * inference it otherwise falls back to (see that function's docblock).
     * Same exception class and read/write-pair shape as
     * tenantPosSimpleModeStatus()/setTenantPosSimpleMode() above.
     *
     * @return array{ok:bool, error:?string}
     */
    function setTenantShopMode(int $tenantId, bool $enabled): array
    {
        try {
            $st = getControlPdo()->prepare("SELECT * FROM tenants WHERE id = ? LIMIT 1");
            $st->execute([$tenantId]);
            $t = $st->fetch();
            if (!$t || $t['status'] === 'deleted') return ['ok' => false, 'error' => t('Tenant not found.')];

            $pw = decryptTenantSecret((string)$t['db_password_encrypted']);
            if ($pw === null) return ['ok' => false, 'error' => t('Could not decrypt tenant credentials.')];

            $tPdo = new PDO(
                'mysql:host=' . $t['db_host'] . ';dbname=' . $t['db_name'] . ';charset=utf8mb4',
                $t['db_username'], $pw,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );
            $tPdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_at)
                VALUES ('shop_mode', ?, NOW())
                ON DUPLICATE KEY UPDATE setting_value = ?, updated_at = NOW()
            ")->execute([$enabled ? '1' : '0', $enabled ? '1' : '0']);

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            error_log('setTenantShopMode(' . $tenantId . '): ' . $e->getMessage());
            return ['ok' => false, 'error' => t('Could not update this tenant right now.')];
        }
    }
}

// ── Shared display helpers for tenant_admin_log ─────────────────────────────
// Used by both the dashboard's Recent Platform Activity panel (last 12) and
// the full Activity log page (up to 500) — one place, so the icon/color/label
// for a given action can never drift between the two views.

if (!function_exists('saTimeAgo')) {
    function saTimeAgo(string $datetime): string
    {
        $diff = time() - strtotime($datetime);
        if ($diff < 60)     return 'just now';
        if ($diff < 3600)   { $m = (int)floor($diff / 60);    return $m . ($m > 1 ? ' minutes ago' : ' minute ago'); }
        if ($diff < 86400)  { $h = (int)floor($diff / 3600);  return $h . ($h > 1 ? ' hours ago'   : ' hour ago'); }
        if ($diff < 604800) { $d = (int)floor($diff / 86400); return $d . ($d > 1 ? ' days ago'    : ' day ago'); }
        return date('d M Y', strtotime($datetime));
    }
}

if (!function_exists('saActionMeta')) {
    /** action => [icon, bootstrap color, human label] */
    function saActionMeta(string $action): array
    {
        static $map = [
            'create'               => ['bi-plus-circle',           'success',   'Created tenant'],
            'create_failed'        => ['bi-x-circle',               'danger',    'Failed to create tenant'],
            'suspend'               => ['bi-pause-circle',           'warning',   'Suspended tenant'],
            'activate'              => ['bi-play-circle',            'primary',   'Activated tenant'],
            'delete'                => ['bi-trash',                  'danger',    'Deleted tenant'],
            'delete_refused'        => ['bi-shield-x',                'secondary', 'Delete refused (name mismatch)'],
            'delete_partial'        => ['bi-exclamation-triangle',   'danger',    'Delete left cleanup debris'],
            'update_features'       => ['bi-grid',                   'primary',   'Updated modules'],
            'update_quotas'         => ['bi-speedometer',            'primary',   'Updated quotas'],
            'platform_feature'      => ['bi-toggles',                'primary',   'Changed a platform-wide module'],
            'sa_credential_change'  => ['bi-person-gear',            'secondary', 'Updated their own account'],
            'plan_create'            => ['bi-box-seam',               'success',   'Created a plan'],
            'plan_update'            => ['bi-box-seam',               'primary',   'Updated a plan'],
            'plan_activate'          => ['bi-play-circle',            'primary',   'Restored a plan'],
            'plan_deactivate'        => ['bi-pause-circle',           'secondary', 'Retired a plan'],
            'apply_plan'             => ['bi-check2-circle',          'success',   'Applied a plan to tenant'],
            'platform_settings'      => ['bi-gear-wide-connected',    'primary',   'Updated platform settings'],
        ];
        return $map[$action] ?? ['bi-activity', 'secondary', ucfirst(str_replace('_', ' ', $action))];
    }
}
