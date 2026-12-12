<?php
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../includes/config.php';
require_once __DIR__ . '/../../../core/permissions.php';

// Phase 2 of security_implementation_plan.md — page-level gate. Admin
// can now grant 'company_profile' to other roles via /user_roles.php.
autoEnforcePermission('company_profile');

// Strictly admin-only by request (2026-07-30) — consolidated inside
// Settings > Admin alongside Users/Roles & Permissions/Payments/Backup/
// Login History/Zoom Integration, no longer delegable via Roles &
// Permissions no matter what is granted (permission row hidden from that
// UI). Reached only via Settings > Admin.
if (!isAdmin()) {
    header('Location: ' . getUrl('unauthorized'));
    exit;
}

require_once __DIR__ . '/../../../header.php';

// Printed company profile (core/company_profile_print.php): its fields only when
// Projects is usable; its Print button only when a project is also registered.
require_once __DIR__ . '/../../../core/company_profile_print.php';
require_once __DIR__ . '/../../../includes/company_profile_print_ui.php';
$cppActive   = projectsModuleActive();
$cppCanPrint = $cppActive && cppPrintAvailable($pdo);

// Initialize variables
$success_msg = $_SESSION['success_msg'] ?? '';
$error_msg = $_SESSION['error_msg'] ?? '';
unset($_SESSION['success_msg'], $_SESSION['error_msg']);

// Default settings if not in DB
$default_settings = [
    'company_name' => 'My Company',
    'company_email' => 'info@example.com',
    'company_phone' => '',
    'company_address' => '',
    'company_website' => '',
    'company_currency' => 'TZS',
    'company_logo' => '',
    'company_tin' => '',
    'company_vrn' => '',
    'company_code_prefix' => '',
    'company_postal_address' => '',
    'company_physical_address' => '',
    // Equity setting used by the Balance Sheet report.
    'share_capital_paid_in' => '0',
    // Appearance (core/nav_layout.php): a company that never chose runs the top bar on desktop (bmsNavLayout()),
    // so the form shows that, never a choice that is not in effect. The rest sits under "More".
    'nav_layout' => 'top',
    'nav_start_folded' => '0',
    'nav_show_counts' => '1',
    'nav_allow_pins' => '1',
];

// Handle Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['print_details'])) {
    if (!$cppActive) {
        $_SESSION['error_msg'] = t('The printed company profile needs the Projects module.');
    } elseif (!hash_equals((string)($_SESSION['csrf_token'] ?? ''), (string)($_POST['_csrf'] ?? ''))) {
        $_SESSION['error_msg'] = t('Your session expired. Please try again.');
    } else {
        try {
            cppSaveDetails($pdo, $_POST, getCurrentUserId());
            logActivity($pdo, getCurrentUserId(), 'Updated company profile print details');
            $_SESSION['success_msg'] = t('Print details saved.');
        } catch (Throwable $e) {
            error_log('company profile print details: ' . $e->getMessage());
            $_SESSION['error_msg'] = t('Could not save the print details. Please try again.');
        }
    }
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '#') . '#print-details');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $pdo->beginTransaction();

        $allowed_fields = [
            'company_name', 'company_email', 'company_phone',
            'company_website', 'company_currency',
            'company_tin', 'company_vrn', 'company_code_prefix',
            'company_postal_address', 'company_physical_address',
            'share_capital_paid_in',
            'nav_layout', 'nav_start_folded', 'nav_show_counts', 'nav_allow_pins',
        ];

        foreach ($allowed_fields as $field) {
            if (isset($_POST[$field])) {
                $value = trim($_POST[$field]);

                // Appearance: only the known values are stored.
                if ($field === 'nav_layout') $value = $value === 'top' ? 'top' : 'side';
                if (in_array($field, ['nav_start_folded', 'nav_show_counts', 'nav_allow_pins'], true)) $value = $value === '1' ? '1' : '0';

                // Currency: one of the supported operating currencies, or the company's
                // current one (a legacy code re-saves unchanged). Anything else keeps the
                // current currency. Mirrored into `currency` (the key the web reads) below.
                if ($field === 'company_currency') {
                    $posted  = strtoupper($value);
                    $current = bmsCompanyCurrency();
                    $value   = ($posted !== '' && (isset(bmsSupportedCurrencies()[$posted]) || $posted === $current)) ? $posted : $current;
                    $company_currency_saved = $value;
                }

                // Document-code prefix: letters only, uppercase, 2–5 chars.
                if ($field === 'company_code_prefix') {
                    $value = strtoupper(preg_replace('/[^A-Za-z]/', '', $value));
                    $value = substr($value, 0, 5);
                }

                // Check if setting exists
                $check = $pdo->prepare("SELECT COUNT(*) FROM system_settings WHERE setting_key = ?");
                $check->execute([$field]);
                $exists = $check->fetchColumn();

                if ($exists) {
                    $stmt = $pdo->prepare("UPDATE system_settings SET setting_value = ?, updated_at = NOW() WHERE setting_key = ?");
                    $stmt->execute([$value, $field]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, setting_group, is_public) VALUES (?, ?, 'company', 1)");
                    $stmt->execute([$field, $value]);
                }
            }
        }

        // Keep the web's `currency` key in step with Company Profile's.
        if (isset($company_currency_saved)) {
            $check = $pdo->prepare("SELECT COUNT(*) FROM system_settings WHERE setting_key = 'currency'");
            $check->execute();
            if ($check->fetchColumn()) {
                $pdo->prepare("UPDATE system_settings SET setting_value = ?, updated_at = NOW() WHERE setting_key = 'currency'")->execute([$company_currency_saved]);
            } else {
                $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, setting_group, is_public) VALUES ('currency', ?, 'general', 1)")->execute([$company_currency_saved]);
            }
        }

        // Handle Logo Upload
        if (isset($_FILES['company_logo']) && $_FILES['company_logo']['error'] === UPLOAD_ERR_OK) {
            // Tenant-scoped, not a hardcoded uploads/system/logo/ — every tenant is
            // served from the same shared webroot, so this used to let one company's
            // logo upload overwrite another company's (see system_settings.php's
            // identical fix — this page duplicates that same upload). bmsUploadsDir()
            // resolves to this request's own tenant subfolder.
            $uploadDir = bmsUploadsDir('system/logo');

            $fileInfo = pathinfo($_FILES['company_logo']['name']);
            $extension = strtolower($fileInfo['extension']);
            $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif'];

            if (in_array($extension, $allowedExtensions)) {
                $newFileName = 'company_logo.' . $extension;
                $targetFile = $uploadDir . $newFileName;

                if (move_uploaded_file($_FILES['company_logo']['tmp_name'], $targetFile)) {
                    // Update DB with relative path
                    $logoPath = bmsUploadsRel('system/logo') . $newFileName;
                    $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, setting_group, is_public) VALUES ('company_logo', ?, 'company', 1) ON DUPLICATE KEY UPDATE setting_value = ?");
                    $stmt->execute([$logoPath, $logoPath]);
                } else {
                    $error_msg = t('Failed to upload logo.');
                }
            } else {
                $error_msg = t('Invalid file type. Only JPG, PNG, and GIF allowed.');
            }
        }

        $pdo->commit();
        $_SESSION['success_msg'] = t('Company profile updated successfully!');
        header("Location: " . $_SERVER['REQUEST_URI']);
        exit();

    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['error_msg'] = t('Error creating/updating profile:') . ' ' . $e->getMessage();
        header("Location: " . $_SERVER['REQUEST_URI']);
        exit();
    }
}

// Fetch current settings
$current_settings = $default_settings;
try {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_group IN ('company', 'general')");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        if (array_key_exists($row['setting_key'], $default_settings)) {
            $current_settings[$row['setting_key']] = $row['setting_value'];
        }
        // Also map some general settings if they match key names
        if ($row['setting_key'] == 'company_name') $current_settings['company_name'] = $row['setting_value'];
        if ($row['setting_key'] == 'company_email') $current_settings['company_email'] = $row['setting_value'];
        if ($row['setting_key'] == 'company_currency') $current_settings['company_currency'] = $row['setting_value'];
    }
} catch (Exception $e) {
    // Silent error, use defaults
}
?>

<?php require_once ROOT_DIR . '/includes/settings_admin_nav.php'; settingsAdminShellOpen('company_profile'); ?>
<div class="container-fluid">
    <div class="row">
        <div class="col-12 mt-4">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
                <div>
                    <h2 class="mb-0"><i class="bi bi-building"></i> <?= t('Company Profile') ?></h2>
                    <p class="text-muted"><?= t("Manage your organization's details and branding") ?></p>
                </div>
                <?php if ($cppCanPrint): ?>
                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#cppPrintModal">
                    <i class="bi bi-printer me-1"></i> <?= t('Print Company Profile') ?>
                </button>
                <?php endif; ?>
            </div>

            <?php if ($success_msg): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <i class="bi bi-check-circle-fill me-2"></i><?= $success_msg ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
                </div>
            <?php endif; ?>

            <?php if ($error_msg): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i><?= $error_msg ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="row">
        <div class="col-lg-8">
            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-header bg-white p-4 border-0">
                    <h5 class="mb-0 fw-bold"><?= t('General Information') ?></h5>
                </div>
                <div class="card-body p-4">
                    <form method="POST" enctype="multipart/form-data">
                        <div class="row g-4">
                            <!-- Logo Upload -->
                            <div class="col-12 mb-3">
                                <label class="form-label fw-bold"><?= t('Company Logo') ?></label>
                                <div class="d-flex align-items-center gap-4">
                                    <div class="bg-light rounded-3 d-flex align-items-center justify-content-center" style="width: 100px; height: 100px; overflow: hidden; border: 2px dashed #dee2e6;">
                                        <?php if (!empty($current_settings['company_logo'])): ?>
                                            <img src="<?= htmlspecialchars('../../../' . $current_settings['company_logo']) ?>" alt="<?= htmlspecialchars(t('Logo')) ?>" class="img-fluid" style="max-height: 100%; width: auto;">
                                        <?php else: ?>
                                            <i class="bi bi-image text-muted fs-2"></i>
                                        <?php endif; ?>
                                    </div>
                                    <div>
                                        <input type="file" class="form-control" name="company_logo" accept="image/*">
                                        <div class="form-text"><?= t('Recommended size: 200x200px. Max size: 2MB. Formats: PNG, JPG.') ?></div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label for="company_name" class="form-label"><?= t('Company Name') ?> *</label>
                                <input type="text" class="form-control" id="company_name" name="company_name" value="<?= htmlspecialchars($current_settings['company_name']) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label for="company_email" class="form-label"><?= t('Company Email') ?> *</label>
                                <input type="email" class="form-control" id="company_email" name="company_email" value="<?= htmlspecialchars($current_settings['company_email']) ?>" required>
                            </div>

                            <div class="col-md-6">
                                <label for="company_code_prefix" class="form-label">
                                    <?= t('Document Code Prefix') ?>
                                    <i class="bi bi-info-circle text-muted" title="<?= t('The 3-letter tag that starts every auto-generated code (invoices, POs, items, customers...). Auto-suggested from the company name; you can override it.') ?>"></i>
                                </label>
                                <div class="input-group">
                                    <input type="text" class="form-control text-uppercase fw-bold" id="company_code_prefix" name="company_code_prefix"
                                           value="<?= htmlspecialchars($current_settings['company_code_prefix']) ?>"
                                           maxlength="5" style="max-width:120px" placeholder="<?= htmlspecialchars(t('e.g. BFS')) ?>">
                                    <button type="button" class="btn btn-outline-secondary" id="suggestPrefixBtn" title="<?= t('Suggest from company name') ?>">
                                        <i class="bi bi-magic"></i>
                                    </button>
                                </div>
                                <div class="form-text">
                                    <?= t('New codes will look like') ?> <code id="prefixPreview"><?= t('BFS-INV-0001') ?></code>.
                                    <?= t('Existing documents keep their old code unless re-saved while still editable.') ?>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <label for="company_phone" class="form-label"><?= t('Phone Number') ?></label>
                                <input type="text" class="form-control" id="company_phone" name="company_phone" value="<?= htmlspecialchars($current_settings['company_phone']) ?>">
                            </div>

                            <div class="col-md-6">
                                <label for="company_website" class="form-label"><?= t('Website') ?></label>
                                <input type="url" class="form-control" id="company_website" name="company_website" value="<?= htmlspecialchars($current_settings['company_website']) ?>" placeholder="https://">
                            </div>

                            <div class="col-md-6">
                                <label for="company_postal_address" class="form-label"><?= t('Postal Address') ?></label>
                                <input type="text" class="form-control" id="company_postal_address" name="company_postal_address" value="<?= htmlspecialchars($current_settings['company_postal_address']) ?>" placeholder="<?= htmlspecialchars(t('e.g. P.O. Box 123, Machame')) ?>">
                            </div>

                            <div class="col-md-6">
                                <label for="company_physical_address" class="form-label"><?= t('Physical Address') ?></label>
                                <input type="text" class="form-control" id="company_physical_address" name="company_physical_address" value="<?= htmlspecialchars($current_settings['company_physical_address']) ?>" placeholder="<?= htmlspecialchars(t('e.g. Moshi-Kilimanjaro')) ?>">
                            </div>


                            <div class="col-md-6">
                                <label for="company_currency" class="form-label"><?= t('Currency') ?></label>
                                <?php
                                // Shows the currency the whole system really uses (`currency`), so saving this
                                // page can never switch it by accident. Legacy codes stay listed and selected.
                                $__cp_cur  = bmsCompanyCurrency();
                                $__cp_list = bmsSupportedCurrencies();
                                ?>
                                <select class="form-select" id="company_currency" name="company_currency">
                                    <?php if (!isset($__cp_list[$__cp_cur])): ?>
                                    <option value="<?= htmlspecialchars($__cp_cur) ?>" selected><?= htmlspecialchars($__cp_cur) ?></option>
                                    <?php endif; ?>
                                    <?php foreach ($__cp_list as $__code => $__meta): ?>
                                    <option value="<?= $__code ?>" <?= $__cp_cur === $__code ? 'selected' : '' ?>><?= $__code ?> — <?= t($__meta['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="col-md-6">
                                <label for="company_tin" class="form-label"><?= t('TIN') ?></label>
                                <input type="text" class="form-control" id="company_tin" name="company_tin" value="<?= htmlspecialchars($current_settings['company_tin']) ?>">
                            </div>

                            <div class="col-md-6">
                                <label for="company_vrn" class="form-label"><?= t('VRN') ?></label>
                                <input type="text" class="form-control" id="company_vrn" name="company_vrn" value="<?= htmlspecialchars($current_settings['company_vrn']) ?>">
                            </div>

                            <!-- Equity (Balance Sheet) -->
                            <div class="col-12 mt-3">
                                <h6 class="text-muted text-uppercase small fw-bold mt-3"><i class="bi bi-cash-stack me-1"></i> <?= t('Equity') ?></h6>
                            </div>
                            <div class="col-md-6">
                                <label for="share_capital_paid_in" class="form-label"><?= str_replace('TZS', bmsCompanyCurrency(), t('Share Capital (Paid-up, TZS)')) ?></label>
                                <input type="number" step="0.01" min="0" class="form-control" id="share_capital_paid_in" name="share_capital_paid_in" value="<?= htmlspecialchars($current_settings['share_capital_paid_in']) ?>">
                                <small class="text-muted"><?= t("Owner's paid-in capital. Used by the Balance Sheet Equity section.") ?></small>
                            </div>

                            <div class="col-12 mt-4">
                                <button type="submit" class="btn btn-primary px-4 py-2">
                                    <i class="bi bi-save me-2"></i><?= t('Save Changes') ?>
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <?php if ($cppActive) cppRenderDetailsCard($pdo); ?>

            <!-- Appearance: the menu layout for everyone (core/nav_layout.php). Two choices; the rest under "More". -->
            <?php $navLayout = $current_settings['nav_layout'] === 'top' ? 'top' : 'side'; ?>
            <div class="card border-0 shadow-sm rounded-4 mt-4" id="appearance">
                <div class="card-header bg-white p-4 border-0 pb-0">
                    <h5 class="mb-1 fw-bold"><i class="bi bi-layout-sidebar me-2 text-primary"></i><?= t('Appearance') ?></h5>
                    <p class="text-muted small mb-0"><?= t('How the menu looks for everyone in the company. Smart POS keeps its own menu.') ?></p>
                    <p class="small mb-0 mt-2 d-lg-none text-primary"><i class="bi bi-phone me-1"></i><?= t('On phones and tablets the side menu is always used; this choice is for computers.') ?></p>
                </div>
                <div class="card-body p-4">
                    <form method="POST">
                        <input type="hidden" name="nav_appearance" value="1">
                        <div class="row g-3">
                            <div class="col-sm-6">
                                <label class="cp-layout <?= $navLayout === 'side' ? 'is-on' : '' ?>">
                                    <span class="cp-mini cp-mini-side" aria-hidden="true"><span class="m-side"></span><span class="m-top"></span></span>
                                    <span class="d-flex align-items-center gap-2"><input class="form-check-input m-0" type="radio" name="nav_layout" value="side" <?= $navLayout === 'side' ? 'checked' : '' ?>> <b><?= t('Side menu') ?></b></span>
                                    <small class="text-muted"><?= t('Menu on the left, slim bar on top. Recommended.') ?></small>
                                </label>
                            </div>
                            <div class="col-sm-6">
                                <label class="cp-layout <?= $navLayout === 'top' ? 'is-on' : '' ?>">
                                    <span class="cp-mini cp-mini-top" aria-hidden="true"><span class="m-bar"></span><span class="m-bar2"></span></span>
                                    <span class="d-flex align-items-center gap-2"><input class="form-check-input m-0" type="radio" name="nav_layout" value="top" <?= $navLayout === 'top' ? 'checked' : '' ?>> <b><?= t('Top bar') ?></b></span>
                                    <small class="text-muted"><?= t('The menu across the top, as before.') ?></small>
                                </label>
                            </div>
                        </div>

                        <a class="d-inline-flex align-items-center gap-1 mt-3 small fw-semibold text-decoration-none" data-bs-toggle="collapse" href="#cpNavMore" role="button" aria-expanded="false" aria-controls="cpNavMore">
                            <i class="bi bi-chevron-down"></i> <?= t('More') ?>
                        </a>
                        <div class="collapse" id="cpNavMore">
                            <div class="border rounded-3 p-3 mt-2">
                                <div class="small text-muted mb-2"><?= t('For the side menu. Each person can still fold the menu and pin pages for themselves.') ?></div>
                                <input type="hidden" name="nav_start_folded" value="0">
                                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="nav_start_folded" name="nav_start_folded" value="1" <?= $current_settings['nav_start_folded'] === '1' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="nav_start_folded"><?= t('Start with the menu folded to icons') ?></label></div>
                                <input type="hidden" name="nav_show_counts" value="0">
                                <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="nav_show_counts" name="nav_show_counts" value="1" <?= $current_settings['nav_show_counts'] !== '0' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="nav_show_counts"><?= t('Show counts of what is waiting (e.g. leave requests)') ?></label></div>
                                <input type="hidden" name="nav_allow_pins" value="0">
                                <div class="form-check"><input class="form-check-input" type="checkbox" id="nav_allow_pins" name="nav_allow_pins" value="1" <?= $current_settings['nav_allow_pins'] !== '0' ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="nav_allow_pins"><?= t('Let each person pin pages to the top of the menu') ?></label></div>
                            </div>
                        </div>

                        <div class="mt-4">
                            <button type="submit" class="btn btn-primary px-4 py-2"><i class="bi bi-save me-2"></i><?= t('Save') ?></button>
                        </div>
                    </form>
                </div>
            </div>
            <style>
                .cp-layout { display: flex; flex-direction: column; gap: 6px; padding: 12px; border: 1px solid #dee2e6; border-radius: 12px; cursor: pointer; height: 100%; }
                .cp-layout:hover { border-color: #86b7fe; }
                .cp-layout.is-on { border-color: #0d6efd; box-shadow: 0 0 0 .2rem rgba(13, 110, 253, .15); }
                .cp-mini { position: relative; display: block; height: 70px; border: 1px solid #dee2e6; border-radius: 8px; overflow: hidden; background: #f6f8fb; }
                .cp-mini > span { position: absolute; display: block; }
                .cp-mini-side .m-side { top: 0; left: 0; bottom: 0; width: 34px; background: #fff; border-right: 1px solid #dee2e6; box-shadow: inset 0 22px 0 -16px #e7f0ff; }
                .cp-mini-side .m-top { top: 0; left: 34px; right: 0; height: 11px; background: #fff; border-bottom: 1px solid #dee2e6; }
                .cp-mini-top .m-bar { top: 0; left: 0; right: 0; height: 10px; background: #0b5ed7; }
                .cp-mini-top .m-bar2 { top: 10px; left: 0; right: 0; height: 9px; background: #0d6efd; }
            </style>
            <script>
            document.querySelectorAll('.cp-layout input[name="nav_layout"]').forEach(function (r) {
                r.addEventListener('change', function () {
                    document.querySelectorAll('.cp-layout').forEach(function (l) { l.classList.toggle('is-on', l.contains(document.querySelector('.cp-layout input[name="nav_layout"]:checked'))); });
                });
            });
            </script>
        </div>

        <div class="col-lg-4">
            <div class="card border-0 shadow-sm rounded-4 mb-4">
                <div class="card-body p-4">
                    <h5 class="fw-bold mb-3"><i class="bi bi-info-circle text-primary me-2"></i><?= t('About') ?></h5>
                    <p class="text-muted small">
                        <?= t('This information will be used across the system, including:') ?>
                    </p>
                    <ul class="text-muted small mb-0">
                        <li class="mb-2"><?= t('Invoices and Receipts headers') ?></li>
                        <li class="mb-2"><?= t('Email notifications signatures') ?></li>
                        <li class="mb-2"><?= t('Reports and exported documents') ?></li>
                        <li><?= t('System branding') ?></li>
                    </ul>
                </div>
            </div>

            <div class="card border-0 shadow-sm rounded-4 bg-primary text-white">
                <div class="card-body p-4 position-relative overflow-hidden">
                    <div class="position-relative z-1">
                        <h5 class="fw-bold mb-2"><?= t('Need Help?') ?></h5>
                        <p class="small opacity-75 mb-0"><?= t('Contact system administrator if you need dynamic changes to core system configurations.') ?></p>
                    </div>
                    <i class="bi bi-headset position-absolute bottom-0 end-0 opacity-25" style="font-size: 5rem; transform: translate(10%, 20%);"></i>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// Mirror of deriveCompanyPrefix() in core/code_generator.php:
// drop parenthetical noise like "(T)", take the first letter of the first three
// remaining words, uppercase.
function derivePrefix(name) {
    const cleaned = (name || '').replace(/\([^)]*\)/g, ' ');
    const words = cleaned.split(/[^A-Za-z0-9]+/).filter(Boolean);
    let letters = '';
    for (const w of words) { letters += w[0].toUpperCase(); if (letters.length >= 3) break; }
    return letters.slice(0, 3);
}

(function () {
    const nameEl    = document.getElementById('company_name');
    const prefixEl  = document.getElementById('company_code_prefix');
    const previewEl = document.getElementById('prefixPreview');
    const suggestBtn= document.getElementById('suggestPrefixBtn');
    if (!prefixEl) return;

    function refreshPreview() {
        const p = (prefixEl.value || derivePrefix(nameEl.value) || 'CMP').toUpperCase();
        previewEl.textContent = p + '-INV-0001';
    }
    // Keep the field uppercase / letters-only as the user types.
    prefixEl.addEventListener('input', function () {
        prefixEl.value = prefixEl.value.replace(/[^A-Za-z]/g, '').toUpperCase();
        refreshPreview();
    });
    // If the prefix is still blank, follow the company name live.
    nameEl.addEventListener('input', function () {
        if (!prefixEl.value) refreshPreview();
    });
    suggestBtn.addEventListener('click', function () {
        prefixEl.value = derivePrefix(nameEl.value);
        refreshPreview();
    });
    refreshPreview();
})();
</script>

<?php if ($cppCanPrint) cppRenderPrintModal(); ?>
<?php settingsAdminShellClose(); ?>
<?php
require_once __DIR__ . '/../../../footer.php';
ob_end_flush();
?>
