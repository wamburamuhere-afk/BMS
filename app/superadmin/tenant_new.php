<?php
require_once __DIR__ . '/../../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * app/superadmin/tenant_new.php — register a company from the panel.
 *
 * The operator-side counterpart to the public register.php. It reaches the same
 * provisioning engine through createTenantAsOperator(), which applies every
 * validation rule the public path applies while skipping the three anti-abuse
 * controls that are wrong for an authenticated operator (honeypot, IP throttle,
 * and the public self-registration master switch).
 *
 * Reads ONLY the control database.
 */
require_once __DIR__ . '/../../core/tenant_admin.php';
require_once __DIR__ . '/../../core/plans.php';
require_once __DIR__ . '/../../core/superadmin_ui.php';
require_once __DIR__ . '/../../helpers.php';

requireSuperadmin();

$me   = currentSuperadmin();
$base = function_exists('tenantBaseDomain') ? (tenantBaseDomain() ?? '') : '';

// 'blank' is the reserved plan self-registration's provisioning-mode switch
// applies internally (tenant_module_control_plan.md §5.1) — it exists to
// represent "nothing", never as something an operator picks by hand here.
$startingPlans = planTablesReady()
    ? array_values(array_filter(listPlans(true), fn($p) => $p['plan_key'] !== 'blank'))
    : [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/png" href="<?= saUrl('assets/images/favicon.png') ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title><?= t('New Company | Platform Administration') ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
    body { background: #fff; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    .panel-card { border: 1px solid #b6ccfe; border-radius: 8px; }
    .panel-card .card-header { background: #e7f0ff; border-bottom: 1px solid #b6ccfe; font-weight: 600; }
    .sub-hint { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
</style>
</head>
<body>

<?php renderSuperadminHeader('tenants', $me); ?>

<div class="container-fluid p-3">
    <h6 class="mb-3"><i class="bi bi-plus-circle text-primary me-1"></i> <?= t('Register a new company') ?></h6>

    <div class="row">
        <div class="col-12 col-xl-8">
            <div class="card panel-card">
                <div class="card-header"><i class="bi bi-building text-primary me-1"></i> <?= t('Company & owner') ?></div>
                <div class="card-body">

                    <div class="alert alert-light border small mb-3">
                        <i class="bi bi-info-circle text-primary me-1"></i>
                        <?= t('This creates a') ?> <strong><?= t('separate database and MySQL user') ?></strong> <?= t('for the company and an owner account that can sign in immediately. It takes up to a minute. If anything fails, nothing is left behind.') ?>
                    </div>

                    <form id="newTenantForm" autocomplete="off">
                        <div class="row g-3">

                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Company name') ?> <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="company_name" required maxlength="191">
                            </div>

                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Subdomain') ?> <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="text" class="form-control sub-hint" name="subdomain" id="f-sub"
                                           required maxlength="32" placeholder="kampunia">
                                    <span class="input-group-text sub-hint"><?= $base !== '' ? '.' . safe_output($base, '') : '' ?></span>
                                </div>
                                <div class="form-text" id="subHint">
                                    <?= t('Lowercase letters, numbers and hyphens. 3–32 characters.') ?>
                                </div>
                            </div>

                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Owner first name') ?></label>
                                <input type="text" class="form-control" name="owner_first_name" maxlength="100">
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Owner last name') ?></label>
                                <input type="text" class="form-control" name="owner_last_name" maxlength="100">
                            </div>

                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Owner email') ?> <span class="text-danger">*</span></label>
                                <input type="email" class="form-control" name="owner_email" required maxlength="191">
                                <div class="form-text"><?= t('They sign in with this address.') ?></div>
                            </div>

                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Account status') ?> <span class="text-danger">*</span></label>
                                <select class="form-select" name="status" required id="f-status" onchange="toggleTrialDate()">
                                    <?php require_once __DIR__ . '/../../core/tenant_lifecycle_policy.php'; $__trialDays = tenantDefaultTrialDays(); ?>
                                    <option value="trial" selected><?= t('Free trial (') ?><?= $__trialDays ?> <?= t('days) — can sign in immediately') ?></option>
                                    <option value="active"><?= t('Active (paid) — no trial') ?></option>
                                </select>
                                <div class="form-text"><?= t('Change the trial start or end later on the company\'s page (Set free trial).') ?></div>
                            </div>

                            <div class="col-12 col-md-6" id="trialDateRow">
                                <label class="form-label"><?= t('Trial ends') ?> <span class="text-muted fw-normal" style="font-size:.85rem"><?= t('(default:') ?> +<?= $__trialDays ?> <?= t('days)') ?></span></label>
                                <input type="date" class="form-control" name="trial_ends_at" id="f-trial-ends">
                                <div class="form-text"><?= t('Leave blank for the standard') ?> <?= $__trialDays ?>-<?= t('day trial, counted from when you click Create.') ?></div>
                            </div>

                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Starting plan') ?></label>
                                <?php if (!$startingPlans): ?>
                                <select class="form-select" name="plan_id" disabled>
                                    <option value=""><?= t('Everything on (no plans created yet)') ?></option>
                                </select>
                                <div class="form-text">
                                    <a href="<?= saUrl('plans') ?>"><?= t('Create a plan') ?></a> <?= t('to offer a curated starting module set here instead.') ?>
                                </div>
                                <?php else: ?>
                                <select class="form-select" name="plan_id">
                                    <option value=""><?= t('Everything on (apply a plan later if needed)') ?></option>
                                    <?php foreach ($startingPlans as $p): ?>
                                    <option value="<?= (int)$p['id'] ?>"><?= safe_output($p['name'], '') ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <div class="form-text">
                                    <?= t('Applied immediately — the company never briefly has every module before this takes effect. Leave blank for today\'s default (everything on).') ?>
                                </div>
                                <?php endif; ?>
                            </div>

                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Owner password') ?> <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="f-pw" name="owner_password" required
                                           autocomplete="new-password">
                                    <button type="button" class="btn btn-outline-secondary" onclick="togglePw('f-pw',this)" tabindex="-1" title="<?= htmlspecialchars(t('Show/hide password')) ?>">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                </div>
                                <div class="form-text"><?= t('At least 8 characters, including a letter and a number.') ?></div>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Confirm password') ?> <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="f-pw2" name="owner_password_confirm" required
                                           autocomplete="new-password">
                                    <button type="button" class="btn btn-outline-secondary" onclick="togglePw('f-pw2',this)" tabindex="-1" title="<?= htmlspecialchars(t('Show/hide password')) ?>">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                </div>
                            </div>

                        </div>

                        <hr class="my-3">
                        <h6 class="mb-1"><?= t('Company profile') ?> <span class="text-muted fw-normal" style="font-size:.85rem"><?= t('(optional)') ?></span></h6>
                        <p class="text-muted small mb-3"><?= t('Pre-fills the company\'s profile. Every field can be left blank and filled in by the company later.') ?></p>

                        <div class="row g-3">
                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Owner Phone') ?></label>
                                <input type="text" class="form-control" name="owner_phone" maxlength="20" placeholder="+255…">
                                <div class="form-text"><?= t('Stored in the platform registry for quick access.') ?></div>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Country') ?></label>
                                <select class="form-select" name="country">
                                    <?php // Same supported list as public registration (core/currency.php); sets the
                                          // company's currency. Tanzania (TZS) is the default.
                                    foreach (bmsRegistrationCountries() as $__ctry): ?>
                                    <option value="<?= htmlspecialchars($__ctry) ?>"<?= $__ctry === 'Tanzania' ? ' selected' : '' ?>><?= htmlspecialchars($__ctry) ?></option>
                                    <?php endforeach; ?>
                                    <option value="<?= BMS_OTHER_COUNTRY ?>"><?= t('Other country (USD)') ?></option>
                                </select>
                                <div class="form-text"><?= t('Sets the company\'s currency: Tanzania TZS, Kenya KES, Burundi BIF, Rwanda RWF, South Sudan SSP, any other country USD. It can be changed later in the company\'s Settings.') ?></div>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Industry') ?></label>
                                <select class="form-select" name="industry">
                                    <option value="">— <?= t('Select') ?> —</option>
                                    <option value="retail"><?= t('Retail / Shop') ?></option>
                                    <option value="restaurant"><?= t('Restaurant / Café') ?></option>
                                    <option value="services"><?= t('Services / Consulting') ?></option>
                                    <option value="manufacturing"><?= t('Manufacturing') ?></option>
                                    <option value="healthcare"><?= t('Healthcare') ?></option>
                                    <option value="transport"><?= t('Transport / Logistics') ?></option>
                                    <option value="other"><?= t('Other') ?></option>
                                </select>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Company size') ?></label>
                                <select class="form-select" name="company_size">
                                    <option value="">— <?= t('Select') ?> —</option>
                                    <option value="1-5"><?= t('1–5 staff') ?></option>
                                    <option value="6-20"><?= t('6–20 staff') ?></option>
                                    <option value="21-100"><?= t('21–100 staff') ?></option>
                                    <option value="100+"><?= t('100+ staff') ?></option>
                                </select>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Company Phone') ?></label>
                                <input type="text" class="form-control" name="phone" maxlength="50">
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Company Email') ?></label>
                                <input type="email" class="form-control" name="email" maxlength="191">
                                <div class="form-text"><?= t('The company\'s contact email, not necessarily the owner\'s sign-in address.') ?></div>
                            </div>
                            <div class="col-12">
                                <label class="form-label"><?= t('Address') ?></label>
                                <textarea class="form-control" name="address" rows="2" maxlength="500"></textarea>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label"><?= t('Website') ?></label>
                                <input type="url" class="form-control" name="website" maxlength="255" placeholder="https://">
                            </div>
                            <div class="col-12 col-md-3">
                                <label class="form-label">TIN</label>
                                <input type="text" class="form-control" name="tin" maxlength="50">
                            </div>
                            <div class="col-12 col-md-3">
                                <label class="form-label">VRN</label>
                                <input type="text" class="form-control" name="vrn" maxlength="50">
                            </div>
                        </div>

                        <!-- P7 — Billing (optional) -->
                        <hr class="my-3">
                        <h6 class="mb-1"><?= t('Billing') ?> <span class="text-muted fw-normal" style="font-size:.85rem"><?= t('(optional)') ?></span></h6>
                        <div class="row g-3 mb-3">
                            <div class="col-12 col-md-4">
                                <label class="form-label"><?= t('Billing Cycle') ?></label>
                                <select class="form-select" name="billing_cycle">
                                    <option value="">— <?= t('not set') ?> —</option>
                                    <option value="monthly"><?= t('Monthly') ?></option>
                                    <option value="annual"><?= t('Annual') ?></option>
                                </select>
                            </div>
                            <div class="col-12 col-md-4">
                                <label class="form-label"><?= t('Amount (TZS)') ?></label>
                                <input type="number" class="form-control" name="billing_amount_tzs" min="0" step="1" placeholder="0">
                            </div>
                            <div class="col-12 col-md-4">
                                <label class="form-label"><?= t('Payment Status') ?></label>
                                <select class="form-select" name="payment_status">
                                    <option value="none"><?= t('Not set') ?></option>
                                    <option value="current"><?= t('Current') ?></option>
                                    <option value="pending"><?= t('Pending') ?></option>
                                    <option value="overdue"><?= t('Overdue') ?></option>
                                </select>
                            </div>
                        </div>

                        <hr class="my-3">
                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-check-circle me-1"></i> <?= t('Create company') ?>
                            </button>
                            <a href="<?= saUrl('tenants') ?>" class="btn btn-secondary"><?= t('Cancel') ?></a>
                        </div>
                    </form>

                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
const SA_CSRF_TOKEN = '<?= csrf_token() ?>';

function toggleTrialDate() {
    const status = document.getElementById('f-status').value;
    document.getElementById('trialDateRow').style.display = status === 'trial' ? '' : 'none';
}
$.ajaxSetup({ headers: { 'X-CSRF-Token': SA_CSRF_TOKEN } });

// Live availability check. Advisory only — the server re-checks on submit, so a
// name taken between typing and submitting is still refused properly.
let subTimer = null;
$('#f-sub').on('input', function () {
    const v = $(this).val().trim().toLowerCase();
    $(this).val(v);
    clearTimeout(subTimer);
    if (v.length < 3) {
        $('#subHint').removeClass('text-danger text-success')
                     .text(<?= tj('Lowercase letters, numbers and hyphens. 3–32 characters.') ?>);
        return;
    }
    subTimer = setTimeout(function () {
        $.getJSON('/ajax/check_subdomain_availability.php', { subdomain: v })
            .done(function (res) {
                const free = !!(res && res.available);
                $('#subHint').toggleClass('text-success', free)
                             .toggleClass('text-danger', !free)
                             .text((res && res.message) || (free ? <?= tj('Available.') ?> : <?= tj('Not available.') ?>));
            })
            .fail(function () {
                $('#subHint').removeClass('text-success text-danger').text(<?= tj('Could not check availability.') ?>);
            });
    }, 350);
});

function togglePw(id, btn) {
    const inp = document.getElementById(id);
    const showing = inp.type === 'text';
    inp.type = showing ? 'password' : 'text';
    btn.querySelector('i').className = showing ? 'bi bi-eye' : 'bi bi-eye-slash';
}

$('#newTenantForm').on('submit', function (e) {
    e.preventDefault();
    const $f   = $(this);
    const btn  = $f.find('[type="submit"]');
    const orig = btn.html();

    const data = $f.serializeArray();
    data.push({ name: '_csrf', value: SA_CSRF_TOKEN });

    btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Creating...') ?>+'');
    Swal.fire({
        title: <?= tj('Creating the company…') ?>,
        html: <?= tj('Building its database and seeding defaults. This can take up to a minute.') ?>,
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    $.ajax({
        url: '/actions/superadmin_create_tenant.php',
        method: 'POST',
        dataType: 'json',
        timeout: 180000,
        data: $.param(data)
    }).done(function (res) {
        if (res && res.success) {
            const url = res.login_url || '';
            if (url) { window.open(url, '_blank', 'noopener,noreferrer'); }
            Swal.fire({
                icon: 'success',
                title: <?= tj('Company created') ?>,
                html: <?= tj('Its database, database user and owner account are ready.') ?>
                    + (url ? '<br><small class="text-muted">'+<?= tj('Login page opened in a new tab.') ?>+'</small>'
                           + '<br><a href="' + $('<div>').text(url).html() + '" target="_blank" rel="noopener">'
                           + $('<div>').text(url).html() + '</a>' : ''),
                confirmButtonColor: '#0d6efd',
                confirmButtonText: <?= tj('Back to tenants') ?>
            }).then(function () { window.location.href = '<?= saUrl('tenants') ?>'; });
        } else {
            Swal.fire({ icon: 'error', title: <?= tj('Could not create the company') ?>,
                        text: (res && res.message) || <?= tj('Something went wrong.') ?> });
        }
    }).fail(function (xhr) {
        let msg = 'Something went wrong.';
        try { const j = JSON.parse(xhr.responseText); if (j && j.message) msg = j.message; } catch (e) {}
        Swal.fire({ icon: 'error', title: <?= tj('Could not create the company') ?>, text: msg });
    }).always(function () {
        btn.prop('disabled', false).html(orig);
    });
});
</script>
</body>
</html>
