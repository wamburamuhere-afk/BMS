<?php
require_once __DIR__ . '/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * core/tenant_provisioner.php
 * ---------------------------
 * Creates a complete, isolated tenant: its own MySQL database, its own MySQL
 * user, the full BMS schema, sensible defaults, and an owner account.
 *
 * The single hard guarantee of this file: **it never leaves a half-created
 * tenant behind.** Applying the schema is a multi-statement batch, and MySQL
 * DDL auto-commits — a failure two hundred tables in leaves those tables on
 * disk, and no transaction can undo them. So every failure path after the
 * database is created tears down the database, the MySQL user, and the registry
 * row, and records why in tenant_provisioning_log.
 *
 * Ordering note — the plan in ternant.md lists "CREATE DATABASE bms_t{id}" as
 * step 2 and "INSERT the tenants row" as step 7, which cannot work: the id in
 * the database name *comes from* that row's AUTO_INCREMENT. The registry row is
 * therefore inserted first as a placeholder, and updated with the real database
 * name, username and encrypted password once provisioning succeeds. A failed
 * attempt deletes the row but does not roll the AUTO_INCREMENT back, so a
 * retry always gets a fresh id and can never collide with an orphan.
 *
 * Public API:
 *   provisionTenant(company, subdomain, ownerEmail, ownerPassword, opts): array
 *   tenantSubdomainError(string): ?string        → validation message, or null
 *   tenantSubdomainAvailable(string): bool       → registry uniqueness check
 *   TENANT_RESERVED_SUBDOMAINS                   → const array
 */

require_once __DIR__ . '/control_db.php';
require_once __DIR__ . '/tenant_crypto.php';
require_once __DIR__ . '/tenant_resolver.php';

if (!function_exists('sendTenantWelcomeEmail')) {
    /**
     * Best-effort welcome email to a brand-new tenant's owner: their sign-in
     * link. A no-op (not an error) when platform email is not yet configured —
     * see core/platform_settings.php's docblock for why platform-originated
     * mail is deliberately separate from any tenant's own SMTP settings.
     *
     * Never throws — called from provisionTenant() AFTER the tenant already
     * exists and is verified working (same discipline as
     * seedTenantCompanyProfile()'s call site: a hiccup here must not tear the
     * tenant down, since the important thing already succeeded).
     */
    function sendTenantWelcomeEmail(string $companyName, string $subdomain, string $ownerEmail): bool
    {
        require_once __DIR__ . '/platform_settings.php';
        require_once __DIR__ . '/mailer.php';

        $mailer = platformMailerOpts();
        if (!$mailer['configured']) return false;   // nothing configured yet — not an error

        $base = tenantBaseDomain();
        if ($base === null || $base === '') return false;

        $scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $loginUrl = $scheme . '://' . $subdomain . '.' . $base . '/login';
        $platformName = getPlatformSetting('platform_name', 'BMS Platform');

        $safeCompany = htmlspecialchars($companyName, ENT_QUOTES, 'UTF-8');
        $safePlatform = htmlspecialchars($platformName, ENT_QUOTES, 'UTF-8');
        $safeUrl = htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8');

        $subject = "Welcome to {$platformName} — {$companyName} is ready";
        $body = "<p>" . t('Hello,') . "</p>"
              . "<p>Your company <strong>{$safeCompany}</strong> is now set up on {$safePlatform}.</p>"
              . "<p><a href=\"{$safeUrl}\" style=\"display:inline-block;background:#0d6efd;color:#fff;"
              . "padding:10px 20px;border-radius:6px;text-decoration:none;\">Sign in to your account</a></p>"
              . "<p style=\"font-size:12px;color:#6c757d;\">Or copy this link: {$safeUrl}</p>";

        return sendEmail($ownerEmail, $subject, $body, $mailer['opts']);
    }
}

/**
 * Subdomains a tenant may not claim. Either already in use by infrastructure,
 * needed for the platform itself, or phishing-adjacent (a tenant calling itself
 * "secure" or "billing" on the platform's own domain).
 * Mirrored in docs/MULTI_TENANCY_CONVENTIONS.md §1.
 */
const TENANT_RESERVED_SUBDOMAINS = [
    'www','admin','superadmin','api','app','mail','smtp','imap','ftp','ns1','ns2','mx',
    'static','cdn','assets','files','download','uploads','status','health','test','staging',
    'dev','demo','sandbox','billing','support','help','docs','blog','login','signup',
    'register','auth','account','accounts','secure','ssl','vpn','git','ci','bms','root',
];

if (!function_exists('tenantSubdomainError')) {
    /**
     * Validate a desired subdomain. Returns a human-readable error, or null if OK.
     * Format-only — does not touch the database, so Phase 5's live availability
     * check can call it on every keystroke.
     */
    function tenantSubdomainError(string $subdomain): ?string
    {
        $s = strtolower(trim($subdomain));

        if ($s === '')                 return t('Please choose a subdomain.');
        if (strlen($s) < 3)            return t('Subdomain must be at least 3 characters.');
        if (strlen($s) > 32)           return t('Subdomain must be 32 characters or fewer.');
        if (!preg_match('/^[a-z0-9][a-z0-9-]*[a-z0-9]$/', $s)) {
            return t('Use lowercase letters, numbers and hyphens only, starting and ending with a letter or number.');
        }
        if (strpos($s, '--') !== false) return t('Subdomain cannot contain two hyphens in a row.');
        if (in_array($s, TENANT_RESERVED_SUBDOMAINS, true)) {
            return t('That subdomain is reserved. Please choose another.');
        }
        return null;
    }
}

if (!function_exists('tenantSubdomainAvailable')) {
    /**
     * True if no tenant has claimed this subdomain.
     *
     * Deliberately counts rows in EVERY status, including 'deleted'. A deleted
     * company keeps its claim so a new signup cannot inherit its subdomain along
     * with the stale bookmarks, emailed links and search results pointing at it.
     */
    function tenantSubdomainAvailable(string $subdomain): bool
    {
        $st = getControlPdo()->prepare("SELECT COUNT(*) FROM tenants WHERE subdomain = ?");
        $st->execute([strtolower(trim($subdomain))]);
        return (int)$st->fetchColumn() === 0;
    }
}

if (!function_exists('generateTenantDbPassword')) {
    /**
     * A 24-character random password for the tenant's MySQL user.
     *
     * The alphabet deliberately excludes quotes, backslash and backtick. Those
     * are all escapable, but this value is interpolated into a CREATE USER
     * statement and read back out of an encrypted column; keeping shell- and
     * SQL-hostile characters out of it entirely removes a whole class of
     * quoting bug from a code path that hands out database credentials.
     */
    function generateTenantDbPassword(int $length = 24): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789!#%*+-=?@^_';
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];   // CSPRNG, not rand()
        }
        return $out;
    }
}

if (!function_exists('logProvisioningStep')) {
    /**
     * Append to the provisioning audit trail.
     *
     * Best-effort by design: a logging failure must never be the thing that
     * breaks a signup, and must never mask the real error being reported.
     * NEVER pass a plaintext password as $message (audited in Phase 9).
     */
    function logProvisioningStep(?int $tenantId, ?string $subdomain, string $step, string $status, ?string $message = null): void
    {
        try {
            getControlPdo()->prepare("
                INSERT INTO tenant_provisioning_log (tenant_id, subdomain, step, status, message)
                VALUES (?,?,?,?,?)
            ")->execute([$tenantId, $subdomain, $step, $status, $message === null ? null : substr($message, 0, 4000)]);
        } catch (Throwable $e) {
            error_log('tenant_provisioning_log write failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('getProvisioningPdo')) {
    /**
     * An administrative connection with NO database selected — it has to create
     * databases and users, which cannot be done from inside the database being
     * created. Reuses the control connection's credentials (see control_db.php).
     */
    function getProvisioningPdo(): PDO
    {
        static $pdo = null;
        if ($pdo instanceof PDO) return $pdo;

        $s = controlDbSettings();
        try {
            $pdo = new PDO(
                'mysql:host=' . $s['host'] . ';charset=utf8mb4',
                $s['user'],
                $s['pass'],
                [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES   => false,
                ]
            );
        } catch (PDOException $e) {
            throw new RuntimeException(
                strtr(t('Cannot open an administrative MySQL connection on {0} as "{1}" (from {2}): {3}'), ['{0}' => $s['host'], '{1}' => $s['user'], '{2}' => $s['source'], '{3}' => $e->getMessage()])
            );
        }
        return $pdo;
    }
}

if (!function_exists('destroyTenantResources')) {
    /**
     * Tear down a tenant's physical resources. Used both by the rollback path
     * here and (Phase 6) by superadmin delete.
     *
     * Each drop is attempted independently: if dropping the database fails we
     * still try to drop the user, because a half-cleaned failure is worse than
     * either single failure. Returns a list of problems, empty on success.
     */
    function destroyTenantResources(?string $dbName, ?string $dbUser): array
    {
        $problems = [];
        try {
            $admin = getProvisioningPdo();
        } catch (Throwable $e) {
            return ['could not open admin connection: ' . $e->getMessage()];
        }

        if ($dbName !== null && $dbName !== '' && preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
            try { $admin->exec("DROP DATABASE IF EXISTS `{$dbName}`"); }
            catch (Throwable $e) { $problems[] = "DROP DATABASE {$dbName}: " . $e->getMessage(); }
        }

        if ($dbUser !== null && $dbUser !== '' && preg_match('/^[A-Za-z0-9_]+$/', $dbUser)) {
            try { $admin->exec("DROP USER IF EXISTS " . $admin->quote($dbUser) . "@'%'"); }
            catch (Throwable $e) { $problems[] = "DROP USER {$dbUser}: " . $e->getMessage(); }
        }

        return $problems;
    }
}

if (!function_exists('seedTenantCompanyProfile')) {
    /**
     * Write what the owner typed at signup into the new tenant's OWN
     * system_settings — the exact keys app/constant/settings/company_profile.php
     * already reads (company_name, company_physical_address,
     * company_postal_address, company_logo). Without this, every new tenant
     * landed on Company Profile with the placeholder "My Company" even though
     * they had just typed their real name at registration.
     *
     * Logo storage is tenant-prefixed (uploads/t{id}/system/logo/), NOT the
     * shared uploads/system/logo/ this used to write to. Every tenant on this
     * server shares one webroot/filesystem (only the database differs), so the
     * old code meant every self-registered company's logo overwrote the exact
     * same physical file — whichever company registered most recently silently
     * became the logo shown on the platform's own legacy/default site too, since
     * that account's logo (set before company_profile.php's own matching fix)
     * still points at that same old shared path. Reported live 2026-09-08.
     *
     * This request is still running on the PARENT host at this point (the
     * visitor is on the public /register page, not yet on the new tenant's own
     * subdomain), so bmsCurrentTenant()/bmsUploadsDir() have not resolved to
     * this tenant and must not be used here — they would still point at the
     * shared, unprefixed folder. $tenantId is passed in explicitly instead, and
     * the path is built to match exactly what bmsTenantPathPrefix() will
     * independently compute once this SAME tenant's later, real requests
     * resolve normally: a freshly self-registered tenant is never the legacy
     * install, so its prefix is unconditionally 't{id}/'. company_profile.php
     * (via bmsUploadsDir('system/logo')) will find the file at the identical
     * path with no change needed on its side.
     */
    function seedTenantCompanyProfile(PDO $tpdo, int $tenantId, string $companyName, array $extra): void
    {
        // use_platform_email = 1 by default: all new tenants route mail through
        // the platform relay without any per-tenant SMTP setup required.
        $values = ['company_name' => $companyName, 'use_platform_email' => '1'];

        if (($extra['physical_address'] ?? '') !== '') {
            $values['company_physical_address'] = $extra['physical_address'];
        }
        if (($extra['postal_address'] ?? '') !== '') {
            $values['company_postal_address'] = $extra['postal_address'];
        }

        // Optional profile fields the operator (or the company itself) may
        // supply at registration time — same keys company_profile.php reads.
        foreach (['phone' => 'company_phone', 'email' => 'company_email',
                  'address' => 'company_address', 'website' => 'company_website',
                  'tin' => 'company_tin', 'vrn' => 'company_vrn',
                  'company_type' => 'company_type'] as $optKey => $settingKey) {
            if (($extra[$optKey] ?? '') !== '') {
                $values[$settingKey] = $extra[$optKey];
            }
        }

        // Operating currency from the registration country (core/currency.php):
        // Kenya → KES, Burundi → BIF, Rwanda → RWF, South Sudan → SSP. Tanzania, an
        // empty or any other country writes NOTHING, so the tenant stays on the TZS
        // default exactly as every tenant did before. Both keys, so web and mobile agree.
        require_once __DIR__ . '/currency.php';
        $seedCurrency = bmsCurrencyForCountry($extra['country'] ?? '');
        if ($seedCurrency !== 'TZS') {
            $values['currency']         = $seedCurrency;
            $values['company_currency'] = $seedCurrency;
        }

        $tmpPath = $extra['logo_tmp_path'] ?? null;
        $ext     = $extra['logo_extension'] ?? null;
        if ($tmpPath && $ext && is_uploaded_file($tmpPath)) {
            require_once __DIR__ . '/tenant_bootstrap.php';   // for bmsEnsureUploadGuard() only — no current-request tenant state used
            $relDir    = 'uploads/t' . $tenantId . '/system/logo/';
            $uploadDir = dirname(__DIR__) . '/' . $relDir;
            if (!is_dir($uploadDir)) @mkdir($uploadDir, 0777, true);
            bmsEnsureUploadGuard($uploadDir);
            $target = $uploadDir . 'company_logo.' . $ext;
            if (move_uploaded_file($tmpPath, $target)) {
                $values['company_logo'] = $relDir . 'company_logo.' . $ext;
            }
        }

        $stmt = $tpdo->prepare("
            INSERT INTO system_settings (setting_key, setting_value, setting_group, is_public)
            VALUES (?, ?, 'company', 1)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        foreach ($values as $key => $value) {
            $stmt->execute([$key, $value]);
        }
    }
}

if (!function_exists('seedTenantPosDefaults')) {
    /**
     * Point of Sale "More" defaults for every new tenant: Simple Mode, Shop Mode
     * and Supplier Access ON; every other POS sub-option stays off until a
     * superadmin enables it. Same keys/lock columns as the setTenant*() writers
     * in core/tenant_admin.php, which remain the only way to change them later.
     */
    function seedTenantPosDefaults(PDO $tpdo, PDO $cpdo, int $tenantId): void
    {
        $stmt = $tpdo->prepare("
            INSERT INTO system_settings (setting_key, setting_value, updated_at)
            VALUES (?, '1', NOW())
            ON DUPLICATE KEY UPDATE setting_value = '1', updated_at = NOW()
        ");
        foreach (['pos_simple_mode', 'shop_mode', 'pos_supplier_access'] as $key) {
            $stmt->execute([$key]);
        }

        $cpdo->prepare("UPDATE tenants SET pos_simple_mode_locked = 1, pos_supplier_access_locked = 1 WHERE id = ?")
             ->execute([$tenantId]);
    }
}

if (!function_exists('provisionTenant')) {
    /**
     * Create a fully working tenant.
     *
     * @param array $opts  'status' => 'active'|'trial' (default 'active'),
     *                     'plan'   => string|null,
     *                     'owner_first_name', 'owner_last_name', 'owner_phone' => string,
     *                     'country', 'industry', 'company_size' => string|null,
     *                     'trial_ends_at' => string|null (Y-m-d H:i:s; defaults to +14 days),
     *                     'physical_address', 'postal_address' => string,
     *                     'skip_welcome_email' => bool (default false) — omit SMTP on mobile/API paths
     *                     'logo_tmp_path', 'logo_extension' => string|null
     * @return array{ok:bool, tenant_id:?int, subdomain:string, db_name:?string,
     *                db_username:?string, error:?string, steps:array}
     */
    function provisionTenant(
        string $companyName,
        string $subdomain,
        string $ownerEmail,
        string $ownerPassword,
        array  $opts = []
    ): array {
        $companyName = trim($companyName);
        $subdomain   = strtolower(trim($subdomain));
        $ownerEmail  = trim($ownerEmail);

        $steps  = [];
        $result = [
            'ok' => false, 'tenant_id' => null, 'subdomain' => $subdomain,
            'db_name' => null, 'db_username' => null, 'error' => null, 'steps' => &$steps,
        ];
        $step = function (string $name, string $status, ?string $msg = null) use (&$steps) {
            $steps[] = ['step' => $name, 'status' => $status, 'message' => $msg];
        };
        $fail = function (string $msg) use (&$result, $step, $subdomain) {
            $step('failed', 'failed', $msg);
            $result['error'] = $msg;
            return $result;
        };

        // ── 1. Validate before touching anything ─────────────────────────────
        if ($companyName === '' || mb_strlen($companyName) < 2) {
            return $fail('Please enter your company name.');
        }
        if (mb_strlen($companyName) > 191) {
            return $fail('Company name must be 191 characters or fewer.');
        }
        if ($err = tenantSubdomainError($subdomain)) {
            return $fail($err);
        }
        if ($ownerEmail === '') {
            return $fail('Please enter a phone number or email.');
        }
        if (strlen($ownerPassword) < 8) {
            return $fail('Password must be at least 8 characters.');
        }
        if (!tenantCredKeyAvailable()) {
            // Refuse rather than store a database password in the clear.
            return $fail('The platform encryption key is not configured. Provisioning is disabled until TENANT_CRED_KEY is set.');
        }

        $status = in_array($opts['status'] ?? 'active', ['active','trial'], true) ? $opts['status'] ?? 'active' : 'active';

        $cpdo = getControlPdo();

        if (!tenantSubdomainAvailable($subdomain)) {
            logProvisioningStep(null, $subdomain, 'validate', 'failed', 'subdomain already taken');
            return $fail('That subdomain is already taken. Please choose another.');
        }
        $step('validate', 'ok');
        logProvisioningStep(null, $subdomain, 'validate', 'ok');

        // ── 2. Reserve the registry row to obtain the tenant id ──────────────
        // Placeholder db_name/username; filled in at step 8 once real.
        // Trial length. Was hard-coded '+14 days' here, so changing how long a
        // trial runs meant a deploy; it is now a platform setting the operator
        // edits in the panel. An explicit trial_ends_at from the caller still
        // wins, which is how the New Company form offers a custom date.
        require_once __DIR__ . '/tenant_lifecycle_policy.php';
        $trialEndsAt = !empty($opts['trial_ends_at'])
            ? $opts['trial_ends_at']
            : date('Y-m-d H:i:s', strtotime('+' . tenantDefaultTrialDays() . ' days'));
        $ownerFirstName = trim((string)($opts['owner_first_name'] ?? ''));
        $ownerLastName  = trim((string)($opts['owner_last_name']  ?? ''));
        $ownerPhone     = trim((string)($opts['owner_phone']      ?? ''));
        $country        = trim((string)($opts['country']          ?? '')) ?: null;
        $industry       = trim((string)($opts['industry']         ?? '')) ?: null;
        $companySize    = trim((string)($opts['company_size']     ?? '')) ?: null;

        try {
            $cpdo->prepare("
                INSERT INTO tenants (company_name, subdomain, db_host, db_name, db_username,
                                     db_password_encrypted, status, plan, owner_email,
                                     trial_ends_at, owner_first_name, owner_last_name, owner_phone,
                                     country, industry, company_size)
                VALUES (?,?,?,'','','', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $companyName, $subdomain, controlDbSettings()['host'],
                $status, $opts['plan'] ?? null, $ownerEmail,
                $trialEndsAt, $ownerFirstName, $ownerLastName, $ownerPhone,
                $country, $industry, $companySize,
            ]);
            $tenantId = (int)$cpdo->lastInsertId();
        } catch (PDOException $e) {
            // A race between the availability check and this insert lands here,
            // and the UNIQUE index is what actually makes it safe.
            $dup = ((string)$e->getCode() === '23000');
            logProvisioningStep(null, $subdomain, 'reserve_registry_row', 'failed', $e->getMessage());
            return $fail($dup
                ? t('That subdomain was just taken by another signup. Please choose another.')
                : t('Could not reserve the tenant record: ') . $e->getMessage());
        }

        $result['tenant_id'] = $tenantId;
        $dbName = 'bms_t' . $tenantId;
        $dbUser = 'bms_u' . $tenantId;
        $result['db_name'] = $dbName;
        $result['db_username'] = $dbUser;
        $step('reserve_registry_row', 'ok', "tenant_id={$tenantId}");
        logProvisioningStep($tenantId, $subdomain, 'reserve_registry_row', 'ok', "db={$dbName} user={$dbUser}");

        // Everything from here can leave physical debris, so it all runs inside
        // a try whose catch tears the whole tenant down.
        $dbPassword = generateTenantDbPassword();

        // Rollback must only destroy what THIS call created. Without these flags
        // the "refusing to overwrite" guard below would be a lie: it throws, and
        // the catch would then cheerfully drop the very database it just refused
        // to touch — destroying whatever data made it worth protecting.
        $createdDb   = false;
        $createdUser = false;

        try {
            $admin = getProvisioningPdo();

            // ── 3. Refuse to reuse leftover resources ────────────────────────
            // AUTO_INCREMENT never rewinds, so a fresh id colliding with an
            // existing database means orphaned debris from an earlier crash.
            // Silently dropping it could destroy real data, so stop instead.
            $exists = (bool)$admin->query(
                "SELECT 1 FROM information_schema.schemata WHERE schema_name = " . $admin->quote($dbName)
            )->fetchColumn();
            if ($exists) {
                throw new RuntimeException(
                    strtr(t('Database {0} already exists — refusing to overwrite it. This is orphaned debris from an earlier failed provision; an administrator must inspect and drop it.'), ['{0}' => $dbName])
                );
            }

            // ── 4. The database ──────────────────────────────────────────────
            $admin->exec("CREATE DATABASE `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci");
            $createdDb = true;
            $step('create_database', 'ok', $dbName);
            logProvisioningStep($tenantId, $subdomain, 'create_database', 'ok', $dbName);

            // ── 5. The dedicated MySQL user, scoped to this database only ────
            $admin->exec("DROP USER IF EXISTS " . $admin->quote($dbUser) . "@'%'");
            $admin->exec("CREATE USER " . $admin->quote($dbUser) . "@'%' IDENTIFIED BY " . $admin->quote($dbPassword));
            $admin->exec("GRANT ALL PRIVILEGES ON `{$dbName}`.* TO " . $admin->quote($dbUser) . "@'%'");
            $admin->exec("FLUSH PRIVILEGES");
            $createdUser = true;
            $step('create_db_user', 'ok', $dbUser);
            logProvisioningStep($tenantId, $subdomain, 'create_db_user', 'ok', $dbUser);   // never the password

            // ── 6. Schema, then defaults ─────────────────────────────────────
            $s = controlDbSettings();
            $tpdo = new PDO(
                "mysql:host={$s['host']};dbname={$dbName};charset=utf8mb4",
                $s['user'], $s['pass'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
            );

            foreach ([
                'apply_schema'    => __DIR__ . '/../schema/tenant_schema_template.sql',
                'apply_seed'      => __DIR__ . '/../schema/tenant_seed_defaults.sql',
                'apply_geography' => __DIR__ . '/../schema/tenant_geography_seed.sql',
            ] as $stepName => $file) {
                if (!is_file($file)) {
                    throw new RuntimeException(strtr(t('{0} is missing from the deployment.'), ['{0}' => basename($file)]));
                }
                $sql = file_get_contents($file);
                if ($sql === false || trim($sql) === '') {
                    throw new RuntimeException(strtr(t('{0} could not be read or is empty.'), ['{0}' => basename($file)]));
                }
                // A mid-batch failure throws but leaves earlier statements applied
                // (DDL auto-commits) — which is exactly why the catch below drops
                // the whole database rather than trying to unpick it.
                $tpdo->exec($sql);
                $step($stepName, 'ok', basename($file));
                logProvisioningStep($tenantId, $subdomain, $stepName, 'ok', basename($file));
            }

            $tableCount = (int)$tpdo->query(
                "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $tpdo->quote($dbName)
            )->fetchColumn();
            if ($tableCount < 100) {
                throw new RuntimeException(strtr(t('Schema looks incomplete — only {0} objects created.'), ['{0}' => $tableCount]));
            }

            // Account-recovery schema. A new tenant is built from
            // schema/tenant_schema_template.sql — a dump that predates these
            // tables — so without this call a company created today would be
            // the only one on the platform unable to reset a password, until
            // the next deploy's tenant migration happened to reach it. Ensuring
            // it here instead of regenerating the template keeps one definition
            // (core/account_recovery_schema.php) authoritative for both paths.
            // Run BEFORE the owner row exists so the UNIQUE username index is
            // in place from the very first account.
            require_once __DIR__ . '/account_recovery_schema.php';
            accountRecoveryEnsureSchema($tpdo);
            $step('ensure_recovery_schema', 'ok');
            logProvisioningStep($tenantId, $subdomain, 'ensure_recovery_schema', 'ok');

            // ── 7. The owner's account ───────────────────────────────────────
            // Look the Admin role up by name rather than hardcoding id 1: the
            // seed file's ids are whatever the source database happened to use.
            $roleId = $tpdo->query("SELECT role_id FROM roles WHERE role_name = 'Admin' LIMIT 1")->fetchColumn();
            if ($roleId === false) {
                $roleId = $tpdo->query("SELECT role_id FROM roles ORDER BY role_id LIMIT 1")->fetchColumn();
            }
            if ($roleId === false) {
                throw new RuntimeException(t('No roles were seeded — the owner would have no permissions.'));
            }

            // The owner's REAL contact details, kept apart from their login name.
            //
            // $ownerEmail is this function's third argument, and it is the
            // account's USERNAME — but it is not always an email: the public
            // signup path (core/tenant_registration.php) passes the phone
            // number there, while the superadmin panel passes an address. This
            // used to write `email = ''` for everyone, which left account
            // recovery with nowhere to send a reset and locked out any admin
            // who forgot their password. Sort the value by what it actually is,
            // and fall back to the caller's explicit owner_contact_email.
            //
            // owner_contact_email is deliberately its own option and NOT
            // $opts['email'] — that one is the COMPANY profile address
            // (seedTenantCompanyProfile), which on an operator-created tenant is
            // routinely a different person, e.g. the company's accountant.
            // Sending password resets there would hand over account recovery.
            $isEmailLogin  = (bool)filter_var($ownerEmail, FILTER_VALIDATE_EMAIL);
            $contactEmail  = trim((string)($opts['owner_contact_email'] ?? ''));
            $ownerUserMail = $isEmailLogin
                ? $ownerEmail
                : (filter_var($contactEmail, FILTER_VALIDATE_EMAIL) ? $contactEmail : '');
            $ownerUserPhone = $ownerPhone !== ''
                ? $ownerPhone
                : (preg_match('/^\+?[0-9]{7,15}$/', $ownerEmail) ? $ownerEmail : '');

            // When the OPERATOR typed this password, somebody outside the
            // company knows how to sign in as its administrator until the owner
            // replaces it. Flag the account so roots.php lets them reach
            // nothing but change-password.php on first sign-in. Self-registration
            // passes false: that owner chose their own password already, and
            // making them change it immediately would be noise.
            $forceChange = !empty($opts['force_password_change']) ? 1 : 0;

            $tpdo->prepare("
                INSERT INTO users (username, password, email, phone, role, user_role, is_admin,
                                   role_id, is_active, first_name, last_name, password_changed_at,
                                   must_change_password)
                VALUES (?,?,?,?,?,?,1,?,1,?,?,NOW(),?)
            ")->execute([
                $ownerEmail,
                password_hash($ownerPassword, PASSWORD_DEFAULT),
                $ownerUserMail,
                $ownerUserPhone,
                'Admin', 'Admin',
                (int)$roleId,
                trim((string)($opts['owner_first_name'] ?? '')) ?: $companyName,
                trim((string)($opts['owner_last_name'] ?? '')) ?: t('Owner'),
                $forceChange,
            ]);
            $step('create_owner_user', 'ok', $ownerEmail);
            logProvisioningStep($tenantId, $subdomain, 'create_owner_user', 'ok', $ownerEmail);

            // ── 8. Prove the tenant's own credentials actually work ──────────
            // Everything above ran as the admin user. If the GRANT were wrong,
            // the failure would otherwise surface at the tenant's first login,
            // long after provisioning reported success.
            $verify = new PDO(
                "mysql:host={$s['host']};dbname={$dbName};charset=utf8mb4",
                $dbUser, $dbPassword,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
            );
            $owners = (int)$verify->query("SELECT COUNT(*) FROM users")->fetchColumn();
            if ($owners !== 1) {
                throw new RuntimeException(strtr(t('Expected exactly 1 owner account, found {0}.'), ['{0}' => $owners]));
            }
            $verify = null;
            $step('verify_tenant_credentials', 'ok');
            logProvisioningStep($tenantId, $subdomain, 'verify_tenant_credentials', 'ok');

            // ── 9. Commit the real values to the registry ────────────────────
            $cpdo->prepare("
                UPDATE tenants
                   SET db_name = ?, db_username = ?, db_password_encrypted = ?, activated_at = ?
                 WHERE id = ?
            ")->execute([
                $dbName, $dbUser, encryptTenantSecret($dbPassword),
                $status === 'active' ? date('Y-m-d H:i:s') : null,
                $tenantId,
            ]);
            $step('finalise_registry', 'ok');
            logProvisioningStep($tenantId, $subdomain, 'finalise_registry', 'ok');

            // ── 9.5 Seed the owner's Company Profile from what they typed ────
            // Best-effort and after finalisation on purpose: the tenant is
            // already fully created and verified working (step 8), so a
            // hiccup writing these optional fields must not tear the whole
            // tenant down. The owner can always fill them in later.
            try {
                seedTenantCompanyProfile($tpdo, $tenantId, $companyName, [
                    'physical_address' => $opts['physical_address'] ?? '',
                    'postal_address'   => $opts['postal_address'] ?? '',
                    'phone'            => $opts['phone'] ?? '',
                    'email'            => $opts['email'] ?? '',
                    'address'          => $opts['physical_address'] ?? '',
                    'company_type'     => $opts['company_type'] ?? '',
                    'country'          => $country ?? '',
                    'logo_tmp_path'    => $opts['logo_tmp_path'] ?? null,
                    'logo_extension'   => $opts['logo_extension'] ?? null,
                ]);
                $step('seed_company_profile', 'ok');
                logProvisioningStep($tenantId, $subdomain, 'seed_company_profile', 'ok');
            } catch (Throwable $e) {
                $step('seed_company_profile', 'failed', $e->getMessage());
                logProvisioningStep($tenantId, $subdomain, 'seed_company_profile', 'failed', $e->getMessage());
            }

            // ── 9.55 POS defaults (Simple Mode, Shop Mode, Supplier Access) ──
            // Best-effort, same discipline as 9.5 — a superadmin can still set
            // them from Tenant > Point of Sale > More if this ever fails.
            try {
                seedTenantPosDefaults($tpdo, $cpdo, $tenantId);
                $step('seed_pos_defaults', 'ok');
                logProvisioningStep($tenantId, $subdomain, 'seed_pos_defaults', 'ok');
            } catch (Throwable $e) {
                $step('seed_pos_defaults', 'failed', $e->getMessage());
                logProvisioningStep($tenantId, $subdomain, 'seed_pos_defaults', 'failed', $e->getMessage());
            }

            // ── 9.6 Welcome email — best-effort, same discipline as 9.5 ──────
            // skip_welcome_email=true lets mobile/API callers opt out of SMTP so
            // a slow mail server cannot push provisioning past the client timeout.
            if (!empty($opts['skip_welcome_email'])) {
                $step('welcome_email', 'ok', 'skipped (caller opted out)');
                logProvisioningStep($tenantId, $subdomain, 'welcome_email', 'ok', 'skipped (caller opted out)');
            } else {
                try {
                    $sent = sendTenantWelcomeEmail($companyName, $subdomain, $ownerEmail);
                    $step('welcome_email', 'ok', $sent ? 'sent' : 'skipped (platform email not configured)');
                    logProvisioningStep($tenantId, $subdomain, 'welcome_email', 'ok',
                        $sent ? 'sent' : 'skipped (platform email not configured, or no base domain resolved)');
                } catch (Throwable $e) {
                    $step('welcome_email', 'failed', $e->getMessage());
                    logProvisioningStep($tenantId, $subdomain, 'welcome_email', 'failed', $e->getMessage());
                }
            }

            // ── 9.7 Apply all pending per-tenant migrations to the new DB ────
            // The schema template is a point-in-time snapshot; new modules add
            // tables via migrations/tenant/ which normally run on deploy. Without
            // this step, a tenant registered after a migration deploy would be
            // missing those tables until the next deploy. Best-effort — a failure
            // here is logged but never blocks the registration itself (the owner
            // can already sign in and a superadmin can retry via
            //   php core/tenant_migration_runner.php --tenant=<id>
            try {
                require_once __DIR__ . '/tenant_migration_runner.php';
                $mr = runTenantMigrations($tenantId);
                if ($mr['ran'] && !empty($mr['tenants'][0])) {
                    $t0  = $mr['tenants'][0];
                    $msg = $t0['failed']
                        ? 'migration failed at ' . $t0['failed'] . ': ' . ($t0['error'] ?? '')
                        : (count($t0['applied']) > 0
                            ? 'applied: ' . implode(', ', $t0['applied'])
                            : 'no pending migrations');
                } else {
                    $msg = t('runner noop: ') . ($mr['reason'] ?? 'no tenants found');
                }
                // A migration that failed must not be logged as "ok" — that is what
                // hid the missing columns on a new company until its first product.
                $migStatus = (!empty($t0['failed']) || !empty($t0['error'])) ? 'failed' : 'ok';
                $step('apply_tenant_migrations', $migStatus, $msg);
                logProvisioningStep($tenantId, $subdomain, 'apply_tenant_migrations', $migStatus, $msg);
            } catch (Throwable $e) {
                $step('apply_tenant_migrations', 'failed', $e->getMessage());
                logProvisioningStep($tenantId, $subdomain, 'apply_tenant_migrations', 'failed', $e->getMessage());
                error_log("provisionTenant: apply_tenant_migrations failed for {$subdomain}: " . $e->getMessage());
            }

            // ── 9.8 First shop (Smart POS sign-up only) — after 9.7 on purpose ──
            // The shop needs the newest shop columns (pos_mode) and, for a restaurant, the
            // restaurant permissions — both arrive with the migrations above. Best-effort like
            // 9.5: the company already works; the owner can add a shop from Shops if this fails.
            // Smart BMS sign-ups and operator-created companies don't pass 'signup_shop'.
            if (!empty($opts['signup_shop']) && is_array($opts['signup_shop'])) {
                try {
                    require_once __DIR__ . '/signup_shop.php';
                    $ownerRow = $tpdo->prepare("SELECT user_id FROM users WHERE username = ? LIMIT 1");
                    $ownerRow->execute([$ownerEmail]);
                    $ss = seedSignupShop($tpdo, $opts['signup_shop'] + ['created_by' => (int)$ownerRow->fetchColumn()]);
                    $msg = $ss['created']
                        ? "{$ss['warehouse_code']} ({$ss['pos_mode']})" . ($ss['roles'] ? '; roles: ' . implode(', ', $ss['roles']) : '')
                        : 'skipped (a shop already exists)';
                    $result['signup_shop'] = $ss;
                    $step('seed_signup_shop', 'ok', $msg);
                    logProvisioningStep($tenantId, $subdomain, 'seed_signup_shop', 'ok', $msg);
                } catch (Throwable $e) {
                    $step('seed_signup_shop', 'failed', $e->getMessage());
                    logProvisioningStep($tenantId, $subdomain, 'seed_signup_shop', 'failed', $e->getMessage());
                    error_log("provisionTenant: seed_signup_shop failed for {$subdomain}: " . $e->getMessage());
                }
            }

            $result['ok'] = true;
            logProvisioningStep($tenantId, $subdomain, 'complete', 'ok');
            return $result;

        } catch (Throwable $e) {
            // ── Rollback: never leave a half-created tenant ──────────────────
            $why = $e->getMessage();
            logProvisioningStep($tenantId, $subdomain, 'rollback', 'started', $why);

            // Only what this call created — see the $createdDb/$createdUser note above.
            $problems = destroyTenantResources(
                $createdDb   ? $dbName : null,
                $createdUser ? $dbUser : null
            );

            try {
                $cpdo->prepare("DELETE FROM tenants WHERE id = ?")->execute([$tenantId]);
            } catch (Throwable $e2) {
                $problems[] = 'DELETE tenants row: ' . $e2->getMessage();
            }

            // The log row deliberately survives the deleted tenant — that is why
            // tenant_provisioning_log.tenant_id has no foreign key.
            logProvisioningStep(
                $tenantId, $subdomain, 'rollback',
                $problems ? 'failed' : 'rolled_back',
                $problems ? implode(' | ', $problems) : 'removed: registry row'
                    . ($createdDb ? ", database {$dbName}" : '')
                    . ($createdUser ? ", user {$dbUser}" : '')
            );
            $step('rollback', $problems ? 'failed' : 'rolled_back', $problems ? implode(' | ', $problems) : null);

            $result['error'] = t('Provisioning failed: ') . $why;
            if ($problems) {
                // Loud, because this is the one state that needs a human.
                $result['error'] .= ' — AND CLEANUP WAS INCOMPLETE: ' . implode(' | ', $problems);
                error_log('TENANT PROVISIONING LEFT DEBRIS for ' . $subdomain . ': ' . implode(' | ', $problems));
            }
            return $result;
        }
    }
}
