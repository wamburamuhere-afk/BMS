<?php
require_once __DIR__ . '/../../core/i18n_boot.php'; // t() safety net (see core/i18n_boot.php)
/**
 * app/superadmin/login.php — platform operator sign-in.
 *
 * Deliberately standalone: it does NOT go through roots.php. That bootstrap
 * loads tenant permissions, i18n and check_auth, all of which assume a tenant
 * user and a tenant database. This page must work when no tenant is involved at
 * all, so it loads only what it needs.
 */
require_once __DIR__ . '/../../core/superadmin_auth.php';
require_once __DIR__ . '/../../helpers.php';

// A tenant subdomain gets a flat 404 — the panel does not advertise itself.
assertSuperadminHost();
superadminSessionReady();

if (isSuperadminLoggedIn()) {
    header('Location: ' . saUrl(''));
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<link rel="icon" type="image/png" href="<?= saUrl('assets/images/favicon.png') ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow">
<title><?= t('Platform Sign In') ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
<style>
    body { background-color: #fff; font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; }
    .login-container {
        max-width: 450px; margin: 5% auto; padding: 2rem; background: #fff;
        border: 1px solid #b6ccfe; border-radius: 10px; box-shadow: 0 5px 15px rgba(0,0,0,.08);
    }
    .brand { text-align: center; margin-bottom: 1.5rem; padding-bottom: 1rem; border-bottom: 1px solid #eee; }
    .brand i { font-size: 2.5rem; }
    .scope-note { background: #e7f0ff; border: 1px solid #b6ccfe; border-radius: 8px; font-size: .875rem; }
</style>
</head>
<body>
<div class="login-container">
    <div class="brand">
        <i class="bi bi-shield-lock-fill text-primary"></i>
        <h4 class="mt-2 mb-0"><?= t('Platform Administration') ?></h4>
        <small class="text-muted"><?= t('Tenant management') ?></small>
    </div>

    <div class="scope-note p-3 mb-3">
        <i class="bi bi-info-circle text-primary me-1"></i>
        <?= t('This sign-in is for platform operators only. It is separate from your company account and does not sign you in to any company\'s system.') ?>
    </div>

    <div id="loginError" class="alert alert-danger d-none" role="alert"></div>

    <!-- Second step, revealed only when the account has two-step sign-in on.
         Until the code is accepted there is no operator session at all. -->
    <div id="step-2fa" class="d-none">
        <p class="text-muted" style="font-size:.9rem;">
            <?= t('Enter the 6-digit code from your authenticator app. You can also use one of your recovery codes.') ?>
        </p>
        <form id="twoFactorForm" autocomplete="off" novalidate>
            <div class="mb-3">
                <label for="totpCode" class="form-label"><?= t('Code') ?></label>
                <div class="input-group">
                    <span class="input-group-text"><i class="bi bi-shield-lock text-primary"></i></span>
                    <input type="text" class="form-control" id="totpCode" name="code"
                           inputmode="text" autocomplete="one-time-code" spellcheck="false"
                           maxlength="12" placeholder="123456" style="letter-spacing:2px;">
                </div>
            </div>
            <button type="submit" class="btn btn-primary w-100" id="btn2fa">
                <i class="bi bi-shield-check me-1"></i> <?= t('Verify') ?>
            </button>
        </form>
        <div class="text-center mt-3">
            <a href="<?= saUrl('login') ?>" class="text-decoration-none" style="font-size:.85rem;">
                <i class="bi bi-arrow-left me-1"></i><?= t('Start again') ?>
            </a>
        </div>
    </div>

    <div id="step-password">
    <form id="superadminLoginForm" autocomplete="off" novalidate>
        <input type="hidden" name="_csrf" value="<?= csrf_token() ?>">

        <div class="mb-3">
            <label for="email" class="form-label"><?= t('Email') ?></label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-envelope text-primary"></i></span>
                <input type="email" class="form-control" id="email" name="email" required autofocus>
            </div>
        </div>

        <div class="mb-3">
            <label for="password" class="form-label"><?= t('Password') ?></label>
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-key text-primary"></i></span>
                <input type="password" class="form-control" id="password" name="password" required>
                <button class="btn btn-outline-secondary" type="button" id="togglePw" title="<?= htmlspecialchars(t('Show password')) ?>">
                    <i class="bi bi-eye"></i>
                </button>
            </div>
        </div>

        <button type="submit" class="btn btn-primary w-100" id="btnSubmit">
            <i class="bi bi-box-arrow-in-right me-1"></i> <?= t('Sign In') ?>
        </button>
    </form>

    <!-- Until this existed, an operator who forgot this password — or who
         tripped the 5-attempt lockout below — could only get back in through
         scripts/create_superadmin.php or raw SQL over SSH. -->
    <div class="text-center mt-3">
        <a href="<?= saUrl('forgot') ?>" class="text-decoration-none" style="font-size:.85rem;">
            <?= t('Forgot your password?') ?>
        </a>
    </div>
    </div><!-- /#step-password -->
</div>

<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
$('#togglePw').on('click', function () {
    const $p = $('#password');
    const show = $p.attr('type') === 'password';
    $p.attr('type', show ? 'text' : 'password');
    $(this).find('i').attr('class', show ? 'bi bi-eye-slash' : 'bi bi-eye');
});

$('#superadminLoginForm').on('submit', function (e) {
    e.preventDefault();
    $('#loginError').addClass('d-none').text('');
    const $btn = $('#btnSubmit').prop('disabled', true)
        .html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Signing in...') ?>+'');

    $.ajax({
        url: '/actions/superadmin_login.php',
        method: 'POST',
        dataType: 'json',
        data: $(this).serialize(),
        success: function (res) {
            if (res && res.success && res.needs_2fa) {
                // Password accepted, but no session exists yet — the server
                // holds only a short-lived pending marker until the code is
                // verified. See attemptSuperadminLogin().
                showTwoFactorStep();
                return;
            }
            if (res && res.success) {
                window.location.href = '<?= saUrl('') ?>';
            } else {
                $('#loginError').removeClass('d-none').text((res && res.message) || <?= tj('Sign in failed.') ?>);
                $('#password').val('').focus();
            }
        },
        error: function () {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Could not reach the server. Please try again.') ?> });
        },
        complete: function () {
            $btn.prop('disabled', false).html('<i class="bi bi-box-arrow-in-right me-1"></i> '+<?= tj('Sign In') ?>+'');
        }
    });
});

function showTwoFactorStep() {
    $('#step-password').addClass('d-none');
    $('#step-2fa').removeClass('d-none');
    $('#loginError').addClass('d-none').text('');
    $('#totpCode').val('').focus();
}

$('#twoFactorForm').on('submit', function (e) {
    e.preventDefault();
    $('#loginError').addClass('d-none').text('');
    const $btn = $('#btn2fa').prop('disabled', true)
        .html('<span class="spinner-border spinner-border-sm me-1"></span> '+<?= tj('Checking...') ?>+'');

    $.ajax({
        url: '/actions/superadmin_login.php',
        method: 'POST',
        dataType: 'json',
        data: { _csrf: $('input[name="_csrf"]').first().val(), step: '2fa', code: $('#totpCode').val() },
        success: function (res) {
            if (res && res.success) {
                window.location.href = '<?= saUrl('') ?>';
            } else {
                $('#loginError').removeClass('d-none').text((res && res.message) || <?= tj('That code is not right.') ?>);
                $('#totpCode').val('').focus();
            }
        },
        error: function () {
            Swal.fire({ icon: 'error', title: <?= tj('Error') ?>, text: <?= tj('Could not reach the server. Please try again.') ?> });
        },
        complete: function () {
            $btn.prop('disabled', false).html('<i class="bi bi-shield-check me-1"></i> '+<?= tj('Verify') ?>+'');
        }
    });
});
</script>
</body>
</html>
