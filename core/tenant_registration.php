<?php
require_once __DIR__ . '/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * core/tenant_registration.php
 * ----------------------------
 * The policy layer around self-registration: is signup open, is this request
 * allowed to try, and what gets recorded about it.
 *
 * Kept separate from core/tenant_provisioner.php on purpose. The provisioner
 * answers "build a tenant correctly"; this file answers "should we build one for
 * THIS caller, right now". Mixing them would mean the internal, trusted callers
 * of provisionTenant() (Phase 7's migration, an operator CLI) had to reason
 * about rate limits meant for anonymous traffic.
 *
 * WHY THE THROTTLE MATTERS. registerTenant() is reachable by anyone on the
 * internet with no credentials, and every success creates a MySQL database and a
 * MySQL user. Unthrottled, a short loop fills the server's disk and its user
 * table. The limits below are the difference between a signup form and a
 * denial-of-service amplifier.
 *
 * Public API:
 *   selfRegistrationOpen(): bool
 *   selfRegistrationClosedReason(): ?string
 *   registrationThrottleCheck(string $ip): ?string   → error message, or null
 *   logRegistrationAttempt(...): void
 *   registerTenant(array $input, string $ip): array
 */

require_once __DIR__ . '/control_db.php';
require_once __DIR__ . '/tenant_resolver.php';
require_once __DIR__ . '/tenant_provisioner.php';
require_once __DIR__ . '/platform_settings.php';
require_once __DIR__ . '/plans.php';
require_once __DIR__ . '/vendor_link.php';   // vlQueueTenantLink()

/**
 * Throttle policy.
 *
 * Per-IP counts exclude trivial validation rejections (outcome='rejected') —
 * a mistyped email or short password should not burn a registration slot.
 * Only real provisioning attempts (success / failed / throttled) count toward
 * the per-IP cap so a team signing up from the same office NAT is not blocked
 * after three typos between them.
 *
 * The global hourly cap already counts only successes (a distributed flood of
 * failures would slip past it, but would hit the per-IP limit instead).
 */
const REGISTRATION_MAX_PER_IP_HOUR  = 10;   // was 3 — raised for shared-NAT offices
const REGISTRATION_MAX_PER_IP_DAY   = 20;   // was 6
const REGISTRATION_MAX_GLOBAL_HOUR  = 40;

if (!function_exists('selfRegistrationOpen')) {
    /** True if the public signup flow should accept registrations right now. */
    function selfRegistrationOpen(): bool
    {
        return selfRegistrationClosedReason() === null;
    }
}

if (!function_exists('selfRegistrationClosedReason')) {
    /**
     * Why signup is unavailable, or null if it is open.
     *
     * Fails CLOSED. Provisioning a tenant that nobody can then reach — because
     * multi-tenancy is off, or the encryption key is missing so its credentials
     * could not be stored safely — would create real databases that are pure
     * liability. Better to refuse than to half-succeed.
     */
    function selfRegistrationClosedReason(): ?string
    {
        if (strtolower(trim((string)getenv('TENANT_SELF_REGISTRATION'))) === 'off') {
            return t('Registration is currently closed.');
        }
        if (!tenantModeEnabled()) {
            // Without routing, a new tenant's subdomain would resolve nowhere.
            return t('Registration is not available on this installation.');
        }
        if (tenantBaseDomain() === null) {
            return t('Registration is not available on this installation.');
        }
        if (!tenantCredKeyAvailable()) {
            // Refuse rather than store a live database password unencrypted.
            error_log('Self-registration blocked: TENANT_CRED_KEY is not configured.');
            return t('Registration is temporarily unavailable. Please try again later.');
        }
        try {
            if (!controlDbReady()) return t('Registration is temporarily unavailable. Please try again later.');
        } catch (Throwable $e) {
            return t('Registration is temporarily unavailable. Please try again later.');
        }
        return null;
    }
}

if (!function_exists('logRegistrationAttempt')) {
    /**
     * Record an attempt. Best-effort: a logging failure must not break signup —
     * but note the throttle reads this table, so a persistent write failure
     * degrades the limiter to "allow", which is why the table is created by a
     * migration rather than lazily.
     */
    function logRegistrationAttempt(
        string $ip, ?string $email, ?string $subdomain,
        string $outcome, ?string $reason = null, ?int $tenantId = null
    ): void {
        try {
            getControlPdo()->prepare("
                INSERT INTO registration_attempts (ip_address, email, subdomain, outcome, reason, tenant_id)
                VALUES (?,?,?,?,?,?)
            ")->execute([
                substr($ip, 0, 45), $email, $subdomain, $outcome,
                $reason === null ? null : substr($reason, 0, 255), $tenantId,
            ]);
        } catch (Throwable $e) {
            error_log('registration_attempts write failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('registrationThrottleCheck')) {
    /**
     * @return ?string  a message to show the caller, or null if within limits.
     *
     * Counts every attempt, not just successes: a script probing subdomains is
     * exactly what needs stopping, and it never reaches a success.
     */
    function registrationThrottleCheck(string $ip): ?string
    {
        try {
            $pdo = getControlPdo();

            // Count only real provisioning attempts (not trivial form-validation
            // rejections) so a team on the same office NAT is not blocked because
            // one member mistyped their password three times.
            $perIpHour = $pdo->prepare("
                SELECT COUNT(*) FROM registration_attempts
                WHERE ip_address = ? AND outcome <> 'rejected'
                  AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
            ");
            $perIpHour->execute([$ip]);
            if ((int)$perIpHour->fetchColumn() >= REGISTRATION_MAX_PER_IP_HOUR) {
                return t('Too many registration attempts from your network. Please try again in an hour.');
            }

            $perIpDay = $pdo->prepare("
                SELECT COUNT(*) FROM registration_attempts
                WHERE ip_address = ? AND outcome <> 'rejected'
                  AND created_at >= DATE_SUB(NOW(), INTERVAL 1 DAY)
            ");
            $perIpDay->execute([$ip]);
            if ((int)$perIpDay->fetchColumn() >= REGISTRATION_MAX_PER_IP_DAY) {
                return t('Too many registrations from your network today. Please try again tomorrow.');
            }

            // A distributed flood would slip past the per-IP limits; this caps the
            // damage to the server regardless of how many addresses are used.
            $global = (int)$pdo->query("
                SELECT COUNT(*) FROM registration_attempts
                WHERE outcome = 'success' AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)
            ")->fetchColumn();
            if ($global >= REGISTRATION_MAX_GLOBAL_HOUR) {
                error_log('Self-registration global hourly cap reached (' . $global . ').');
                return t('We are receiving an unusual number of signups. Please try again shortly.');
            }
        } catch (Throwable $e) {
            error_log('registrationThrottleCheck: ' . $e->getMessage());
            return null;   // never block a genuine signup because the counter broke
        }

        return null;
    }
}

if (!function_exists('registerTenant')) {
    /**
     * The public signup entry point: gate, throttle, validate, provision, record.
     *
     * @param array  $in  company_name, subdomain, owner_email, owner_password,
     *                    owner_first_name, owner_last_name, company_physical_address,
     *                    company_postal_address, logo_tmp_path, logo_extension,
     *                    plan_key + plan_term (optional, see registrationPlanChoice()),
     *                    website (honeypot)
     * @return array{ok:bool, error:?string, tenant_id:?int, subdomain:?string, login_url:?string}
     */
    function registerTenant(array $in, string $ip): array
    {
        $fail = function (string $msg, string $outcome, ?string $email, ?string $sub) use ($ip) {
            logRegistrationAttempt($ip, $email, $sub, $outcome, $msg);
            return ['ok' => false, 'error' => $msg, 'tenant_id' => null, 'subdomain' => null, 'login_url' => null];
        };

        $company = trim((string)($in['company_name'] ?? ''));
        $sub     = strtolower(trim((string)($in['subdomain'] ?? '')));
        // Spaces, dashes, dots and brackets are formatting ("0712-345-678", "(+255) 712 345 678"),
        // so they are removed before the digits-only check — the same rule register.php shows.
        $phone   = preg_replace('/[\s().\-]+/', '', (string)($in['owner_phone'] ?? ''));
        $pw      = (string)($in['owner_password'] ?? '');

        // ── Is signup open at all? ───────────────────────────────────────────
        if ($closed = selfRegistrationClosedReason()) {
            return $fail($closed, 'rejected', $phone ?: null, $sub ?: null);
        }

        // ── Honeypot ─────────────────────────────────────────────────────────
        // A field hidden from humans by CSS. Anything that fills it is a bot, so
        // it is refused with the same wording a person would see — never a hint
        // that the trap exists.
        if (trim((string)($in['website'] ?? '')) !== '') {
            return $fail('Registration could not be completed.', 'rejected', $phone ?: null, $sub ?: null);
        }

        // ── Throttle ─────────────────────────────────────────────────────────
        if ($msg = registrationThrottleCheck($ip)) {
            logRegistrationAttempt($ip, $phone ?: null, $sub ?: null, 'throttled', $msg);
            return ['ok' => false, 'error' => $msg, 'tenant_id' => null, 'subdomain' => null, 'login_url' => null];
        }

        // ── Validate before doing any work ───────────────────────────────────
        if ($company === '' || mb_strlen($company) < 2) {
            return $fail('Please enter your company name.', 'rejected', $phone ?: null, $sub ?: null);
        }
        if ($err = tenantSubdomainError($sub)) {
            return $fail($err, 'rejected', $phone ?: null, $sub ?: null);
        }
        if (!preg_match('/^\+?[0-9]{7,15}$/', $phone)) {
            return $fail('Please enter a valid phone number (digits only, 7–15 characters).', 'rejected', $phone ?: null, $sub);
        }
        // Login username, chosen on the web form. Callers that send none (mobile
        // app, older tests) keep the phone number as the username, as before.
        $username = trim((string)($in['owner_username'] ?? ''));
        if ($username === '') {
            $username = $phone;
        } elseif (!preg_match('/^[A-Za-z][A-Za-z0-9._-]{2,49}$/', $username)) {
            return $fail('Username must start with a letter and use only letters, numbers, dots, hyphens or underscores (3–50 characters).',
                'rejected', $phone, $sub);
        }
        // .claude/security.md §20 — 8+ chars, at least one letter and one digit.
        if (strlen($pw) < 8 || !preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
            return $fail('Password must be at least 8 characters and include a letter and a number.',
                'rejected', $phone, $sub);
        }
        if (($in['owner_password_confirm'] ?? $pw) !== $pw) {
            return $fail('The two passwords do not match.', 'rejected', $phone, $sub);
        }
        if (!tenantSubdomainAvailable($sub)) {
            return $fail('That subdomain is already taken. Please choose another.', 'rejected', $phone, $sub);
        }

        // ── Phone uniqueness — one account per phone number ──────────────────
        try {
            $phoneCheck = getControlPdo()->prepare(
                "SELECT COUNT(*) FROM tenants WHERE owner_phone = ? AND status != 'deleted'"
            );
            $phoneCheck->execute([$phone]);
            if ((int)$phoneCheck->fetchColumn() > 0) {
                return $fail('An account with this phone number is already registered. Please log in instead.',
                    'rejected', $phone, $sub);
            }
        } catch (Throwable $e) {
            error_log('registerTenant phone uniqueness check failed: ' . $e->getMessage());
        }

        // ── Provision ────────────────────────────────────────────────────────
        // provisionTenant() guarantees all-or-nothing: on failure there is no
        // orphaned database, MySQL user or registry row to clean up here.
        // Email is REQUIRED here, where it used to be optional.
        //
        // It is the only channel this platform can actually send a password
        // reset on — there is no SMS gateway (api/test_sms_config.php makes no
        // HTTP call). An owner who signs up without one has no way back into
        // their own company if they forget their password, and no way for the
        // platform to help them that does not amount to an operator taking
        // their word for it over the phone. Collecting it once at signup is the
        // difference between a self-service reset and a lost business.
        //
        // The mobile path (api/mobile/register.php) still accepts a blank
        // address: rejecting there would break app versions already installed
        // on people's phones. Those tenants are surfaced in the superadmin panel
        // by accountsWithoutRecoveryContact() instead.
        $ownerEmail = trim((string)($in['owner_email'] ?? ''));
        if ($ownerEmail === '') {
            return $fail('Please enter your email address — it is the only way to reset your password if you forget it.',
                'rejected', $phone, $sub);
        }
        if (!filter_var($ownerEmail, FILTER_VALIDATE_EMAIL)) {
            return $fail('Please enter a valid email address.', 'rejected', $phone, $sub);
        }
        // One free trial per owner email too, not only per phone.
        if (registrationEmailTaken($ownerEmail)) {
            return $fail('An account with this email address is already registered. Please log in instead.',
                'rejected', $phone, $sub);
        }

        // The plan the visitor picked — checked against the live catalogue
        // before any database is created (the browser only sends keys).
        $choice = registrationPlanChoice((string)($in['plan_key'] ?? ''), (string)($in['plan_term'] ?? ''));
        if (!$choice['ok']) {
            return $fail($choice['error'], 'rejected', $phone, $sub);
        }

        // The plan must belong to the product the visitor picked, so a hand-edited
        // link cannot start a Smart BMS trial on a Smart POS plan or the reverse.
        $productKey = trim((string)($in['product_key'] ?? ''));
        if ($productKey !== '' && !empty($choice['plan'])
            && (string)($choice['plan']['product_key'] ?? '') !== $productKey) {
            return $fail('The plan you chose does not belong to that product. Please choose again.', 'rejected', $phone, $sub);
        }
        // Smart BMS is not self-service: the company is built now but stays locked
        // until a superadmin approves it (approveBmsTenant()). Smart POS is instant.
        $needsApproval = (string)($choice['plan']['product_key'] ?? '') === 'bms_full';

        // defer_emails: the web form sends the welcome + superadmin emails in a
        // follow-up request (sendDeferredRegistrationEmails), so SMTP time is
        // never part of the visitor's wait. The result carries what to send.
        $deferEmails = !empty($in['defer_emails']);

        // Smart POS (retail or restaurant) starts with its first shop already made from these details
        // (core/signup_shop.php). Smart BMS keeps its own path: held for approval, no shop.
        require_once __DIR__ . '/signup_shop.php';
        $posBusiness = signupPosBusiness($in['pos_business'] ?? 'retail');
        $signupShop = $needsApproval ? null : [
            'name'           => $company,
            'pos_mode'       => $posBusiness,
            'phone'          => $phone,
            'email'          => $ownerEmail,
            'address'        => trim((string)($in['company_physical_address'] ?? '')),
            'country'        => trim((string)($in['country'] ?? '')),
            'contact_person' => trim(trim((string)($in['owner_first_name'] ?? '')) . ' ' . trim((string)($in['owner_last_name'] ?? ''))),
        ];

        $r = provisionTenant($company, $sub, $username, $pw, [
            // A self-registered company starts on its free trial (trial_ends_at is set
            // by provisionTenant()). 'trial' signs in exactly like 'active', but it is
            // the status the expiry clock reads — 'active' with no paid-until date
            // never ran out and showed "No end date" on the Subscription page.
            'status'            => 'trial',
            'owner_first_name'  => trim((string)($in['owner_first_name'] ?? '')),
            'owner_last_name'   => trim((string)($in['owner_last_name'] ?? '')),
            'owner_phone'       => $phone,
            // Owner's own address → users.email, so a password reset has
            // somewhere to go. Distinct from 'email' below (company profile).
            'owner_contact_email' => $ownerEmail,
            'country'           => trim((string)($in['country']       ?? '')),
            'industry'          => trim((string)($in['industry']      ?? '')),
            'company_size'      => trim((string)($in['company_size']  ?? '')),
            'physical_address'  => trim((string)($in['company_physical_address'] ?? '')),
            'postal_address'    => trim((string)($in['company_postal_address'] ?? '')),
            'phone'             => $phone,
            'email'             => $ownerEmail,
            'logo_tmp_path'       => $in['logo_tmp_path'] ?? null,
            'logo_extension'      => $in['logo_extension'] ?? null,
            'company_type'        => mb_substr(trim((string)($in['business_type'] ?? '')), 0, 60),
            'skip_welcome_email'  => !empty($in['skip_welcome_email']) || $needsApproval || $deferEmails,
            'signup_shop'         => $signupShop,
        ]);

        if (!$r['ok']) {
            // The provisioner's message can name internal objects; log the detail
            // and show the visitor something plain.
            error_log('Self-registration failed for ' . $sub . ': ' . $r['error']);
            logRegistrationAttempt($ip, $phone, $sub, 'failed', $r['error']);
            $public = (stripos((string)$r['error'], 'already taken') !== false
                    || stripos((string)$r['error'], 'just taken') !== false)
                ? t('That subdomain is already taken. Please choose another.')
                : t('We could not finish setting up your account. Please try again shortly.');
            return ['ok' => false, 'error' => $public, 'tenant_id' => null, 'subdomain' => null, 'login_url' => null];
        }

        finishSelfRegistration((int)$r['tenant_id'], $choice, $ownerEmail, $needsApproval ? 'retail' : $posBusiness);
        if ($needsApproval) {
            holdTenantForApproval((int)$r['tenant_id']);
        }

        logRegistrationAttempt($ip, $phone, $sub, 'success', null, $r['tenant_id']);

        // Notify all superadmins by email — best-effort, never fatal. When the
        // emails are deferred, the panel bell still rings now; only SMTP waits.
        $bmsPlan = $needsApproval ? (string)($choice['plan']['name'] ?? '') : null;
        try {
            notifySuperadminsOfNewRegistration((int)$r['tenant_id'], $sub, $ownerEmail, $company, $bmsPlan, true, !$deferEmails);
        } catch (Throwable $_notifyE) {
            error_log('notifySuperadminsOfNewRegistration threw: ' . $_notifyE->getMessage());
        }

        return [
            'ok' => true, 'error' => null,
            'tenant_id' => $r['tenant_id'],
            'subdomain' => $sub,
            'login_url' => tenantLoginUrl($sub),
            'username'  => $username,
            'pending_approval' => $needsApproval,
            'deferred_emails'  => $deferEmails ? [
                'tenant_id' => (int)$r['tenant_id'], 'subdomain' => $sub, 'owner_email' => $ownerEmail,
                'company' => $company, 'bms_plan' => $bmsPlan, 'welcome' => !$needsApproval,
            ] : null,
        ];
    }
}

if (!function_exists('registrationEmailTaken')) {
    /** True when a live company already registered with this owner email. */
    function registrationEmailTaken(string $email): bool
    {
        $email = trim($email);
        if ($email === '') return false;
        try {
            if (!controlColumnExists('tenants', 'owner_contact_email')) return false;
            $st = getControlPdo()->prepare(
                "SELECT COUNT(*) FROM tenants WHERE LOWER(owner_contact_email) = LOWER(?) AND status != 'deleted'");
            $st->execute([$email]);
            return (int)$st->fetchColumn() > 0;
        } catch (Throwable $e) {
            error_log('registrationEmailTaken: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('registrationPlanChoice')) {
    /**
     * The plan a new company starts its trial on (service_plans_plan.md Phase 3).
     *
     * Only plans that are active, public and belong to a product shown on
     * registration can be chosen. With no such plan at all, registration works
     * exactly as before (ok, no plan). A missing key picks the default: the
     * "Most popular" plan, else the first; a missing term picks its default.
     *
     * @return array{ok:bool, error:?string, plan:?array, term_key:?string}
     */
    function registrationPlanChoice(string $planKey, string $termKey): array
    {
        $planKey = trim($planKey); $termKey = trim($termKey);
        $none = ['ok' => true, 'error' => null, 'plan' => null, 'term_key' => null];
        $gone = ['ok' => false, 'error' => t('The plan you chose is no longer available. Please choose again.'),
                 'plan' => null, 'term_key' => null];
        try {
            $offers = listPublicOffers(null, true);
        } catch (Throwable $e) {
            error_log('registrationPlanChoice: ' . $e->getMessage());
            $offers = [];
        }
        $plans = [];
        foreach ($offers as $prod) foreach ($prod['plans'] as $p) $plans[] = $p;
        if (!$plans) return $planKey === '' ? $none : $gone;

        if ($planKey === '') {
            $pick = null;
            foreach ($plans as $p) if ($p['is_popular']) { $pick = $p; break; }
            $pick = $pick ?? $plans[0];
            $termKey = '';
        } else {
            $pick = null;
            foreach ($plans as $p) if ($p['plan_key'] === $planKey) { $pick = $p; break; }
            if (!$pick) return $gone;
        }

        $term = null;
        foreach ($pick['prices'] as $pr) {
            if ($termKey !== '' ? $pr['term_key'] === $termKey : $pr['is_default']) { $term = $pr; break; }
        }
        if (!$term && $termKey === '') $term = $pick['prices'][0];
        if (!$term) return $gone;

        $row = getPlanByKey($pick['plan_key']);
        if (!$row || !(int)$row['is_active']) return $gone;
        return ['ok' => true, 'error' => null, 'plan' => $row, 'term_key' => $term['term_key']];
    }
}

if (!function_exists('finishSelfRegistration')) {
    /**
     * Everything that happens to a freshly provisioned self-registered company,
     * shared by the web form and the mobile app worker so both start the same.
     * Best-effort throughout: the owner can already sign in, so a failure here is
     * logged for a superadmin to finish, never fatal.
     *
     * @param array|null $choice       registrationPlanChoice() result, or null
     * @param string     $posBusiness  'restaurant' switches Restaurant POS on (after the plan, so the plan
     *                                 cannot take it away); 'retail' (default) changes nothing
     */
    function finishSelfRegistration(int $tenantId, ?array $choice, string $contactEmail, string $posBusiness = 'retail'): void
    {
        // tenant_module_control_plan.md §5.1 — the platform-wide switch for
        // the UNATTENDED path only (nobody at the platform in the loop yet).
        // Default 'all' is today's exact behaviour: everything on, byte-
        // identical, nothing further happens here. A failure to apply the
        // 'blank' plan is never fatal to registration itself — the owner can
        // already sign in — it just means "everything on" stands, same as if
        // the switch were 'all'; logged so it can be finished manually.
        if (getPlatformSetting('tenant_default_provisioning', 'all') === 'none') {
            $blank = getPlanByKey('blank');
            if ($blank) {
                $ar = applyPlanToTenant($tenantId, (int)$blank['id']);
                if (!$ar['ok']) {
                    error_log('finishSelfRegistration: blank-plan apply failed for tenant ' . $tenantId . ': ' . $ar['error']);
                }
            } else {
                error_log('finishSelfRegistration: provisioning switch is "none" but the reserved "blank" plan is missing — run scripts/setup_control_db.php');
            }
        }

        // Apply self-registration defaults: Simple Mode ON + only POS/Warehouses.
        try {
            applySelfRegistrationDefaults($tenantId);
        } catch (Throwable $_defaultsE) {
            error_log('applySelfRegistrationDefaults threw: ' . $_defaultsE->getMessage());
        }

        // The chosen plan decides the modules and limits (after the defaults,
        // so it wins). Its product then sets the modes (platformProductProfile()):
        // Smart POS keeps the shop defaults above, Smart BMS turns them off.
        if ($choice && !empty($choice['plan'])) {
            $ar = applyPlanToTenant($tenantId, (int)$choice['plan']['id']);
            if (!$ar['ok']) {
                error_log('finishSelfRegistration: plan "' . $choice['plan']['plan_key'] . '" apply failed for tenant '
                    . $tenantId . ': ' . $ar['error']);
            } else {
                logTenantAdminAction($tenantId, null, 'registration_plan',
                    'Signed up on ' . $choice['plan']['name'] . ' (' . $choice['plan']['plan_key'] . ', term ' . $choice['term_key'] . ')');
            }
        }

        // A restaurant sign-up: Restaurant POS on — the same switch Superadmin flips under
        // Tenant › Point of Sale › More. Same Smart POS plan as retail; the restaurant is a switch,
        // not a plan (applyPlanToTenant() keeps it on through later plan changes).
        if ($posBusiness === 'restaurant') {
            $fr = setTenantFeatures($tenantId, ['restaurant_pos' => true]);
            if (!$fr['ok']) {
                error_log('finishSelfRegistration: Restaurant POS could not be switched on for tenant ' . $tenantId . ': ' . $fr['error']);
            } else {
                logTenantAdminAction($tenantId, null, 'registration_restaurant', 'Signed up as a restaurant — Restaurant POS switched on');
            }
        }

        $contactEmail = trim($contactEmail);
        if ($contactEmail !== '') {
            try {
                if (controlColumnExists('tenants', 'owner_contact_email')) {
                    getControlPdo()->prepare("UPDATE tenants SET owner_contact_email = ? WHERE id = ?")
                        ->execute([mb_substr($contactEmail, 0, 191), $tenantId]);
                }
            } catch (Throwable $e) {
                error_log('finishSelfRegistration: contact email not saved for tenant ' . $tenantId . ': ' . $e->getMessage());
            }
        }

        // One BJP customer for the new company (service_plans_plan.md Phase 4, D3).
        // Queued here; BJP's own install creates it (vlDrainLinkQueue), since only
        // it can see BJP's books.
        vlQueueTenantLink($tenantId);
    }
}

if (!function_exists('applySelfRegistrationDefaults')) {
    /**
     * Applied once, right after self-registration, to set the new tenant's
     * default experience: Simple Mode ON (locked so the tenant cannot toggle
     * it themselves), with only POS and Warehouses enabled. All other modules
     * start denied; a superadmin must explicitly grant them from the tenant panel.
     *
     * Best-effort — a failure here is logged but never fails the registration
     * itself. The owner can already sign in, and a superadmin can fix the
     * module/mode state manually.
     */
    function applySelfRegistrationDefaults(int $tenantId): void
    {
        // Turn off every module except 'pos' and 'warehouses'.
        // 'warehouses' must stay on because 'pos' depends on it.
        $desired = [];
        foreach ([
            'sales', 'procurement', 'tenders', 'hr', 'assets', 'projects',
            'ai_assistant', 'esignature', 'crm', 'communication', 'documents',
            'compliance', 'finance',
            // POS "More" sub-features — explicit so they start off even when the
            // platform's new-tenant default for them is on.
            'pos_advanced', 'restaurant_pos',
        ] as $key) {
            $desired[$key] = false;
        }
        $fr = setTenantFeatures($tenantId, $desired);
        if (!$fr['ok']) {
            error_log('applySelfRegistrationDefaults: setTenantFeatures failed for tenant '
                . $tenantId . ': ' . $fr['error']);
        }

        // Simple Mode ON and locked — only a superadmin can change it from
        // the tenant detail panel; the tenant's own admin cannot toggle it.
        $sr = setTenantPosSimpleMode($tenantId, true, true);
        if (!$sr['ok']) {
            error_log('applySelfRegistrationDefaults: setTenantPosSimpleMode failed for tenant '
                . $tenantId . ': ' . $sr['error']);
        }

        // Shop Mode ON — self-registered tenants are small retail shops; "Shop/Duka"
        // wording fits better than "Warehouse/Ghala" from day one.
        $sm = setTenantShopMode($tenantId, true);
        if (!$sm['ok']) {
            error_log('applySelfRegistrationDefaults: setTenantShopMode failed for tenant '
                . $tenantId . ': ' . $sm['error']);
        }

        // Supplier Access ON — a shop buys stock from suppliers and needs to record
        // payments to them without the full Procurement module being enabled.
        $sa = setTenantSupplierAccess($tenantId, true, false);
        if (!$sa['ok']) {
            error_log('applySelfRegistrationDefaults: setTenantSupplierAccess failed for tenant '
                . $tenantId . ': ' . $sa['error']);
        }
    }
}

if (!function_exists('notifySuperadminsOfNewRegistration')) {
    /**
     * Email every superadmin when a new company self-registers.
     * Best-effort — never fatal to the registration itself.
     * Same pattern as notifySuperadminsOfModuleRequest() in core/module_requests.php.
     */
    function notifySuperadminsOfNewRegistration(
        int $tenantId, string $subdomain, string $ownerEmail, string $companyName, ?string $bmsPlan = null,
        bool $bell = true, bool $mail = true
    ): void {
        require_once __DIR__ . '/platform_settings.php';
        require_once __DIR__ . '/mailer.php';

        // The panel bell first — it does not depend on SMTP being configured.
        if ($bell && $bmsPlan !== null) {
            require_once __DIR__ . '/superadmin_notifications.php';
            insertSaNotification($tenantId, 'bms_request', $companyName, $subdomain);
        }
        if (!$mail) return;

        $mailer = platformMailerOpts();
        if (!$mailer['configured']) return;   // SMTP not set up yet — silently skip

        $safeCompany = htmlspecialchars($companyName,  ENT_QUOTES, 'UTF-8');
        $safeEmail   = htmlspecialchars($ownerEmail,   ENT_QUOTES, 'UTF-8');
        $safeSub     = htmlspecialchars($subdomain,    ENT_QUOTES, 'UTF-8');
        $ts          = date('Y-m-d H:i:s T');

        if ($bmsPlan !== null) {
            $safePlan = htmlspecialchars($bmsPlan, ENT_QUOTES, 'UTF-8');
            $panel    = 'https://' . superadminHostForLinks() . '/tenants/view?id=' . $tenantId;
            $subject  = "Smart BMS request awaiting your approval: {$companyName}";
            $body     = "<p><strong>{$safeCompany}</strong> registered for <strong>Smart BMS</strong> and is waiting for your approval.</p>"
                      . "<ul>"
                      . "<li><strong>Plan:</strong> {$safePlan}</li>"
                      . "<li><strong>Subdomain:</strong> {$safeSub}</li>"
                      . "<li><strong>Owner email:</strong> {$safeEmail}</li>"
                      . "<li><strong>Tenant ID:</strong> {$tenantId}</li>"
                      . "<li><strong>Registered at:</strong> {$ts}</li>"
                      . "</ul>"
                      . "<p>The account is locked until you approve it. <a href=\"" . htmlspecialchars($panel, ENT_QUOTES, 'UTF-8') . "\">Open it in the admin panel</a> to Approve or Decline.</p>";
        } else {
            $subject = "New company registered: {$companyName}";
            $body    = "<p>" . t('A new company has registered on the platform.') . "</p>"
                     . "<ul>"
                     . "<li><strong>Company:</strong> {$safeCompany}</li>"
                     . "<li><strong>Subdomain:</strong> {$safeSub}</li>"
                     . "<li><strong>Owner email:</strong> {$safeEmail}</li>"
                     . "<li><strong>Tenant ID:</strong> {$tenantId}</li>"
                     . "<li><strong>Registered at:</strong> {$ts}</li>"
                     . "</ul>"
                     . "<p>" . t('View details in the platform admin panel under') . " <strong>" . t('Companies') . "</strong>.</p>";
        }

        try {
            $emails = getControlPdo()->query("SELECT email FROM superadmins")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($emails as $to) {
                sendEmail((string)$to, $subject, $body, $mailer['opts']);
            }
        } catch (Throwable $e) {
            error_log('notifySuperadminsOfNewRegistration: ' . $e->getMessage());
        }
    }
}

if (!function_exists('sendDeferredRegistrationEmails')) {
    /**
     * The emails registerTenant() left out when called with defer_emails:
     * the owner's welcome (to the address they typed — their username is often
     * not an email) and the superadmin notice. The bell already rang.
     * Best-effort, never throws.
     *
     * @param array $d registerTenant()'s 'deferred_emails' value
     */
    function sendDeferredRegistrationEmails(array $d): void
    {
        $sub = (string)($d['subdomain'] ?? '');
        if ($sub === '') return;
        if (!empty($d['welcome']) && filter_var((string)($d['owner_email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
            try {
                require_once __DIR__ . '/tenant_provisioner.php';
                sendTenantWelcomeEmail((string)$d['company'], $sub, (string)$d['owner_email']);
            } catch (Throwable $e) {
                error_log('sendDeferredRegistrationEmails welcome: ' . $e->getMessage());
            }
        }
        try {
            notifySuperadminsOfNewRegistration((int)$d['tenant_id'], $sub, (string)$d['owner_email'],
                (string)$d['company'], $d['bms_plan'] ?? null, false, true);
        } catch (Throwable $e) {
            error_log('sendDeferredRegistrationEmails notify: ' . $e->getMessage());
        }
    }
}

// ─── Smart BMS approval ──────────────────────────────────────────────────────
// A Smart BMS signup is provisioned like any other, then parked as
// status='suspended' + suspension_reason='awaiting_approval' so tenant_bootstrap
// locks it with its own message. A superadmin approves (trial starts that day)
// or declines (reason='approval_declined'); a declined owner gets an emailed
// link that turns the same company into a Smart POS trial instead.

if (!function_exists('superadminHostForLinks')) {
    function superadminHostForLinks(): string
    {
        $label = strtolower(trim((string)getenv('SUPERADMIN_SUBDOMAIN'))) ?: 'superadmin';
        return $label . '.' . (tenantBaseDomain() ?? '');
    }
}

if (!function_exists('holdTenantForApproval')) {
    function holdTenantForApproval(int $tenantId): void
    {
        $pdo = getControlPdo();
        try {
            $pdo->prepare("UPDATE tenants SET status='suspended', suspended_at=NOW(), suspension_reason='awaiting_approval' WHERE id=?")
                ->execute([$tenantId]);
        } catch (Throwable $e) {
            // suspension_reason not yet expanded on this host (setup_control_db.php
            // not run) — the company must still never open unapproved.
            error_log('holdTenantForApproval: ' . $e->getMessage());
            $pdo->prepare("UPDATE tenants SET status='suspended', suspended_at=NOW(), suspension_reason='manual' WHERE id=?")
                ->execute([$tenantId]);
        }
        logTenantAdminAction($tenantId, null, 'bms_awaiting_approval', 'Smart BMS signup held for superadmin approval');
    }
}

if (!function_exists('tenantApprovalState')) {
    /** 'awaiting' | 'declined' | null for a tenants row. */
    function tenantApprovalState(array $t): ?string
    {
        if (($t['status'] ?? '') !== 'suspended') return null;
        $r = (string)($t['suspension_reason'] ?? '');
        return $r === 'awaiting_approval' ? 'awaiting' : ($r === 'approval_declined' ? 'declined' : null);
    }
}

if (!function_exists('bmsDeclineToken')) {
    function bmsDeclineToken(int $tenantId, string $subdomain): string
    {
        require_once __DIR__ . '/tenant_crypto.php';
        $key = hash_hmac('sha256', 'bms-decline-switch-to-pos', tenantCredKeyRaw());
        return hash_hmac('sha256', $tenantId . '|' . $subdomain, $key);
    }
}

if (!function_exists('emailTenantOwner')) {
    /** Best-effort email to the owner's real address. */
    function emailTenantOwner(array $t, string $subject, string $body): void
    {
        require_once __DIR__ . '/mailer.php';
        try {
            if (!isset($t['owner_contact_email']) && controlColumnExists('tenants', 'owner_contact_email')) {
                $st = getControlPdo()->prepare("SELECT owner_contact_email FROM tenants WHERE id = ?");
                $st->execute([(int)$t['id']]);
                $t['owner_contact_email'] = (string)$st->fetchColumn();
            }
            $to = vlTenantContactEmail($t);
            $mailer = platformMailerOpts();
            if ($to === '' || !$mailer['configured']) return;
            sendEmail($to, $subject, $body, $mailer['opts']);
        } catch (Throwable $e) {
            error_log('emailTenantOwner: ' . $e->getMessage());
        }
    }
}

if (!function_exists('startTenantTrialNow')) {
    function startTenantTrialNow(int $tenantId): void
    {
        require_once __DIR__ . '/tenant_lifecycle_policy.php';
        // 'trial', not 'active': see registerTenant(). The trial counts from now.
        $start = controlColumnExists('tenants', 'trial_starts_at') ? ', trial_starts_at = NOW()' : '';
        getControlPdo()->prepare("
            UPDATE tenants
               SET status='trial', suspended_at=NULL, suspension_reason=NULL, grace_until=NULL,
                   trial_ends_at = DATE_ADD(NOW(), INTERVAL ? DAY), activated_at = NOW() $start
             WHERE id = ?
        ")->execute([tenantDefaultTrialDays(), $tenantId]);
    }
}

if (!function_exists('approveBmsTenant')) {
    /** @return array{ok:bool, error:?string} */
    function approveBmsTenant(int $tenantId): array
    {
        $t = getTenant($tenantId);
        if (!$t) return ['ok' => false, 'error' => t('Tenant not found.')];
        if (tenantApprovalState($t) === null) {
            return ['ok' => false, 'error' => t('This company is not waiting for approval.')];
        }
        startTenantTrialNow($tenantId);
        logTenantAdminAction($tenantId, $t['subdomain'], 'approve_bms', 'Smart BMS approved; trial starts today');

        $login = htmlspecialchars(tenantLoginUrl($t['subdomain']), ENT_QUOTES, 'UTF-8');
        $user  = htmlspecialchars((string)$t['owner_email'], ENT_QUOTES, 'UTF-8');
        emailTenantOwner($t, 'Your Smart BMS account is approved',
            '<p>' . t('Good news — your Smart BMS account for') . ' <strong>' . htmlspecialchars($t['company_name'], ENT_QUOTES, 'UTF-8') . '</strong> has been approved.</p>'
            . '<p>' . t('Your free trial starts today.') . '</p>'
            . '<ul><li><strong>' . t('Sign in at:') . '</strong> <a href="' . $login . '">' . $login . '</a></li>'
            . '<li><strong>' . t('Username:') . '</strong> ' . $user . '</li></ul>'
            . '<p>' . t('Use the password you chose when you registered.') . '</p>');
        try {   // the owner's SMS notice, only when the super admin switched it on (core/sms_notices.php)
            require_once __DIR__ . '/sms_notices.php';
            smsNoticeSend($tenantId, 'approved', 'approved');
        } catch (Throwable $e) {
            error_log('approveBmsTenant sms notice: ' . $e->getMessage());
        }
        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('declineBmsTenant')) {
    /** @return array{ok:bool, error:?string} */
    function declineBmsTenant(int $tenantId, string $reason = ''): array
    {
        $t = getTenant($tenantId);
        if (!$t) return ['ok' => false, 'error' => t('Tenant not found.')];
        if (tenantApprovalState($t) !== 'awaiting') {
            return ['ok' => false, 'error' => t('This company is not waiting for approval.')];
        }
        getControlPdo()->prepare("UPDATE tenants SET suspension_reason='approval_declined' WHERE id=?")->execute([$tenantId]);
        logTenantAdminAction($tenantId, $t['subdomain'], 'decline_bms', $reason !== '' ? $reason : null);

        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $link = $scheme . '://' . (tenantBaseDomain() ?? '') . '/continue-smart-pos.php?id=' . $tenantId
              . '&t=' . bmsDeclineToken($tenantId, $t['subdomain']);
        $safeLink = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
        emailTenantOwner($t, 'About your Smart BMS request',
            '<p>' . t('Thank you for registering') . ' <strong>' . htmlspecialchars($t['company_name'], ENT_QUOTES, 'UTF-8') . '</strong>.</p>'
            . '<p>' . t('We are not able to approve Smart BMS for your company at this time.') . ''
            . ($reason !== '' ? t(' Reason: ') . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . '.' : '') . '</p>'
            . '<p>' . t('You can start right away with') . ' <strong>' . t('Smart POS') . '</strong> ' . t('instead — selling, stock, credit sales, expenses and reports — free for the first days of your trial:') . '</p>'
            . '<p><a href="' . $safeLink . '">Continue with Smart POS</a></p>');
        return ['ok' => true, 'error' => null];
    }
}

if (!function_exists('continueDeclinedAsPos')) {
    /**
     * The declined owner's emailed link: same company, same username and
     * password, now a Smart POS trial starting today.
     *
     * @return array{ok:bool, error:?string, login_url:?string, username:?string, company:?string}
     */
    function continueDeclinedAsPos(int $tenantId, string $token): array
    {
        $fail = fn(string $m) => ['ok' => false, 'error' => $m, 'login_url' => null, 'username' => null, 'company' => null];
        $t = getTenant($tenantId);
        if (!$t || !hash_equals(bmsDeclineToken($tenantId, (string)$t['subdomain']), $token)) {
            return $fail('This link is not valid.');
        }
        if (tenantApprovalState($t) !== 'declined') {
            return $fail('This link has already been used or is no longer valid. Try signing in.');
        }

        applySelfRegistrationDefaults($tenantId);
        $plan = getControlPdo()->query("SELECT id FROM plans WHERE product_key = 'bms_shop' AND is_active = 1
                                        ORDER BY is_popular DESC, tier_rank, sort_order LIMIT 1")->fetchColumn();
        if ($plan) {
            $ar = applyPlanToTenant($tenantId, (int)$plan);
            if (!$ar['ok']) error_log('continueDeclinedAsPos: plan apply failed for tenant ' . $tenantId . ': ' . $ar['error']);
        }
        startTenantTrialNow($tenantId);
        logTenantAdminAction($tenantId, $t['subdomain'], 'switch_to_pos', 'Declined Smart BMS owner continued with Smart POS');

        return ['ok' => true, 'error' => null, 'login_url' => tenantLoginUrl($t['subdomain']),
                'username' => (string)$t['owner_email'], 'company' => (string)$t['company_name']];
    }
}

if (!function_exists('tenantLoginUrl')) {
    /** Absolute sign-in URL for a tenant's own subdomain. */
    function tenantLoginUrl(string $subdomain): string
    {
        $base   = tenantBaseDomain() ?? '';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        return $scheme . '://' . $subdomain . ($base !== '' ? '.' . $base : '') . '/login';
    }
}
