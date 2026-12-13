<?php
ob_start();
require_once __DIR__ . '/../../../roots.php';
require_once __DIR__ . '/../../../includes/config.php';
require_once __DIR__ . '/../../../core/permissions.php';
require_once __DIR__ . '/../../../core/backup.php';

// Phase 2 of security_implementation_plan.md — page-level gate. The
// existing isAdmin() check below stays as a second layer of defence,
// but this gate is what lets admin grant access to other roles via
// /user_roles.php (whereas isAdmin() alone permanently locks them out).
autoEnforcePermission('backup_restore');

require_once __DIR__ . '/../../../header.php';

if (!isAdmin()) {
    header("Location: unauthorized.php");
    exit();
}

// bmsBackupDir(), never a literal path: every tenant subdomain is served from
// the SAME webroot, so a hardcoded backups/ is shared by all of them — the
// glob() further down would list, and the download route would serve, every
// other tenant's full database dump. MUST stay in step with the identical call
// in api/backup_actions.php so create/list/download/restore/delete agree.
require_once __DIR__ . '/../../../core/tenant_bootstrap.php';
$backupsDir = bmsBackupDir();

// ── Nothing heavy runs while this page loads ─────────────────────
// This page used to make the once-a-day fallback backup (full ZIP: database +
// uploads/) and read the database size from information_schema BEFORE sending
// anything to the browser, holding the PHP session lock the whole time. On a
// server without the scheduled backup that made the first open of each day as
// slow as a full backup, and every open slow while the backup kept failing.
// Now the page only checks whether the daily backup is due (two small file
// reads); the browser then asks api/backup_actions.php to run it and to report
// the database size of bmsCurrentDbName() — the database this request owns —
// after the page is already on screen. The authoritative scheduled backup is
// still cron/backup_all_tenants.php.
$autoBackupDue = bms_auto_backup_due($backupsDir);

// CSRF — page relies on the global CSRF_TOKEN exposed by header.php (§21).
// The legacy per-page generateCsrfToken() was removed because the JS below
// sends the global token, and a second parallel session key only caused the
// "Invalid or expired request" failure we just fixed.
$sqlBackups = glob($backupsDir . '*.sql') ?: [];
$zipBackups = glob($backupsDir . '*.zip') ?: [];
$backups    = array_filter(array_merge($sqlBackups, $zipBackups), 'is_file');
rsort($backups);
$apiUrl  = getUrl('api/backup_actions.php');
?>

<?php require_once ROOT_DIR . '/includes/settings_admin_nav.php'; settingsAdminShellOpen('backup_restore'); ?>
<div class="container-fluid">
    <div class="row">
        <div class="col-12 mt-4">
            <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                    <h2 class="mb-0"><i class="bi bi-hdd-network"></i> <?= t('Backup & Restore') ?></h2>
                    <p class="text-muted mb-0"><?= t('Manage database backups and system restoration points') ?></p>
                </div>
                <span class="badge bg-info p-2 rounded-pill fs-6"><?= t('Database:') ?> <span id="dbSizeValue">…</span> MB</span>
            </div>

            <div id="autoBackupNotice" class="alert alert-info d-none" role="status">
                <i class="bi bi-clock-history me-2"></i>
                <span id="autoBackupText"></span>
            </div>
        </div>
    </div>

    <!-- ── Top Cards ── -->
    <div class="row">

        <!-- Create Backup -->
        <div class="col-md-4 mb-4">
            <div class="card border-0 shadow-sm h-100 rounded-4">
                <div class="card-body p-4 text-center">
                    <div class="mb-3">
                        <i class="bi bi-cloud-arrow-down text-primary" style="font-size:3rem;"></i>
                    </div>
                    <h5 class="fw-bold"><?= t('Create New Backup') ?></h5>
                    <p class="text-muted small mb-4"><?= t('Generate a complete backup: database + all uploaded files (images, documents, attachments).') ?></p>
                    <button type="button" class="btn btn-primary w-100 py-2" onclick="createBackup()">
                        <i class="bi bi-plus-circle me-2"></i><?= t('Generate Backup') ?>
                    </button>
                </div>
            </div>
        </div>

        <!-- Upload & Restore -->
        <div class="col-md-4 mb-4">
            <div class="card border-0 shadow-sm h-100 rounded-4">
                <div class="card-body p-4 text-center">
                    <div class="mb-3">
                        <i class="bi bi-cloud-arrow-up text-success" style="font-size:3rem;"></i>
                    </div>
                    <h5 class="fw-bold"><?= t('Restore from File') ?></h5>
                    <p class="text-muted small mb-4"><?= t('Upload a .zip (full backup) or .sql (database only) file to restore.') ?></p>
                    <div class="input-group mb-3">
                        <input type="file" class="form-control" id="uploadBackupFile" accept=".sql,.zip">
                    </div>
                    <button type="button" class="btn btn-success w-100 py-2" onclick="uploadRestore()">
                        <i class="bi bi-upload me-2"></i><?= t('Upload & Restore') ?>
                    </button>
                </div>
            </div>
        </div>

        <!-- Info -->
        <div class="col-md-4 mb-4">
            <div class="card border-0 shadow-sm h-100 rounded-4 bg-light">
                <div class="card-body p-4">
                    <h5 class="fw-bold mb-3"><i class="bi bi-info-circle text-primary me-2"></i><?= t('Important Notes') ?></h5>
                    <ul class="text-muted small ps-3 mb-0">
                        <li class="mb-2"><strong><?= t('.zip backups') ?></strong> <?= t('include the database AND all uploaded files (images, documents, attachments).') ?></li>
                        <li class="mb-2"><strong><?= t('.sql backups') ?></strong> <?= t('include database only — uploaded files are NOT restored.') ?></li>
                        <li class="mb-2"><?= t('Restoring a backup will') ?> <strong><?= t('overwrite') ?></strong> <?= t('all current data.') ?></li>
                        <li class="mb-2"><?= t('A safety snapshot of the current database is created automatically before every restore.') ?></li>
                        <li class="mb-2"><?= t('Automatic backups: full backup every night, database snapshot every 6 hours. Kept: snapshots 2 days, nightly 7 days, weekly 4 weeks, monthly 12 months — the 3 newest are never deleted.') ?></li>
                        <li><?= t('Large restores may take a few minutes — do not close the page.') ?></li>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <!-- ── Backups Table ── -->
    <div class="row">
        <div class="col-12">
            <div class="card border-0 shadow-sm rounded-4">
                <div class="card-header bg-white p-4 border-0 d-flex justify-content-between align-items-center">
                    <h5 class="mb-0 fw-bold"><?= t('Existing Backups') ?></h5>
                    <span class="badge bg-secondary"><?= count($backups) ?> <?= t('Files') ?></span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table id="backupsTable" class="table table-hover align-middle mb-0 w-100">
                            <thead class="bg-light text-muted small text-uppercase fw-bold">
                                <tr>
                                    <th class="ps-4"><?= t('Filename') ?></th>
                                    <th><?= t('Date Created') ?></th>
                                    <th><?= t('Size') ?></th>
                                    <th class="text-end pe-4"><?= t('Actions') ?></th>
                                </tr>
                            </thead>
                            <tbody id="backupsTableBody">
                                    <?php foreach ($backups as $backup):
                                        $fn      = basename($backup);
                                        $bytes   = filesize($backup);
                                        $fsize   = $bytes >= 1048576
                                            ? round($bytes / 1048576, 2) . ' MB'
                                            : round($bytes / 1024, 2) . ' KB';
                                        $fdate   = date('d M Y, h:i A', filemtime($backup));
                                        $fnJs    = addslashes($fn);
                                        // Scheduled 6-hourly snapshots are ZIPs too, but database only.
                                        $isZip   = strtolower(pathinfo($fn, PATHINFO_EXTENSION)) === 'zip'
                                                && strpos($fn, 'auto_snapshot_') !== 0;
                                    ?>
                                        <tr id="row-<?= md5($fn) ?>">
                                            <td class="ps-4 fw-bold text-dark">
                                                <?php if ($isZip): ?>
                                                    <i class="bi bi-file-zip text-success me-2"></i>
                                                <?php else: ?>
                                                    <i class="bi bi-file-earmark-code text-secondary me-2"></i>
                                                <?php endif; ?>
                                                <?= htmlspecialchars($fn) ?>
                                                <?php if ($isZip): ?>
                                                    <span class="badge bg-success ms-1" style="font-size:.65rem;"><?= t('Full backup') ?></span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary ms-1" style="font-size:.65rem;"><?= t('DB only') ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-muted"><?= htmlspecialchars($fdate) ?></td>
                                            <td><?= htmlspecialchars($fsize) ?></td>
                                            <td class="text-end pe-4">
                                                <div class="dropdown">
                                                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                                        <i class="bi bi-gear"></i>
                                                    </button>
                                                    <ul class="dropdown-menu dropdown-menu-end">
                                                        <li>
                                                            <button type="button" class="dropdown-item"
                                                                onclick="restoreBackup('<?= $fnJs ?>')">
                                                                <i class="bi bi-clock-history me-2 text-warning"></i> <?= t('Restore') ?>
                                                            </button>
                                                        </li>
                                                        <li>
                                                            <a href="<?= htmlspecialchars(getUrl('download_backup')) ?>?file=<?= urlencode($fn) ?>"
                                                               class="dropdown-item">
                                                                <i class="bi bi-download me-2 text-primary"></i> <?= t('Download') ?>
                                                            </a>
                                                        </li>
                                                        <li><hr class="dropdown-divider"></li>
                                                        <li>
                                                            <button type="button" class="dropdown-item text-danger"
                                                                onclick="deleteBackup('<?= $fnJs ?>', '<?= md5($fn) ?>')">
                                                                <i class="bi bi-trash me-2"></i> <?= t('Delete') ?>
                                                            </button>
                                                        </li>
                                                    </ul>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const BACKUP_API  = '<?= addslashes($apiUrl) ?>';
const AUTO_BACKUP_DUE = <?= $autoBackupDue ? 'true' : 'false' ?>;

// §UI-2 — DataTable on the backups list (search / sort / paginate; Actions
// column not sortable). DataTable's emptyTable text handles the no-backups case.
$(function () {
    if (!$.fn.DataTable.isDataTable('#backupsTable')) {
        $('#backupsTable').DataTable({
            responsive: false,
            scrollX: true,
            pageLength: 25,
            order: [],
            columnDefs: [{ orderable: false, targets: -1 }],
            language: { emptyTable: <?= json_encode(t('No backups found. Create one to get started.')) ?>, zeroRecords: <?= json_encode(t('No matching backups.')) ?> }
        });
    }
});
// ── After the page is shown: database size + daily fallback backup ──
// Both used to run on the server before the page could open (see the PHP at
// the top). The backup runs in its own request; the page stays usable.
$(function () {
    backupPost({ action: 'db_size' })
        .then(res => { if (res.success) $('#dbSizeValue').text(res.size_mb); })
        .catch(() => {});

    if (!AUTO_BACKUP_DUE) return;
    const $box = $('#autoBackupNotice'), $txt = $('#autoBackupText');
    $txt.text(<?= json_encode(t("Making today's automatic backup in the background. You can keep working.")) ?>);
    $box.removeClass('d-none alert-warning alert-success').addClass('alert-info');
    backupPost({ action: 'auto_backup' })
        .then(res => {
            if (!res.ran) { $box.addClass('d-none'); return; }
            if (res.success) {
                $box.removeClass('alert-info').addClass('alert-success');
                $txt.empty()
                    .append($('<strong>').text(<?= json_encode(t('Auto backup created:')) ?> + ' '))
                    .append(document.createTextNode(res.filename + ' '))
                    .append($('<a href="#" class="alert-link ms-1">').text(<?= json_encode(t('Refresh the list')) ?>)
                        .on('click', e => { e.preventDefault(); location.reload(); }));
            } else {
                $box.removeClass('alert-info').addClass('alert-warning');
                $txt.text(<?= json_encode(t("Today's automatic backup did not finish. It will be tried again in an hour.")) ?> + ' ' + (res.message || ''));
            }
        })
        .catch(() => $box.addClass('d-none'));
});
// CSRF_TOKEN is declared globally by header.php — declaring it again here
// throws "Identifier 'CSRF_TOKEN' has already been declared" and aborts
// this entire <script> block (silently breaking every backup button).

// ── Shared POST helper ───────────────────────────────────────────
// CSRF is sent via the X-CSRF-Token header on every request — the canonical
// transport accepted by csrf_check() in helpers.php (§21). Using the header
// keeps the contract identical for both url-encoded and FormData bodies.
function backupPost(data, isFormData = false) {
    if (!isFormData) {
        return fetch(BACKUP_API, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-Token': CSRF_TOKEN
            },
            body: new URLSearchParams(data)
        }).then(r => r.json());
    }
    return fetch(BACKUP_API, {
        method: 'POST',
        headers: { 'X-CSRF-Token': CSRF_TOKEN },
        body: data
    }).then(r => r.json());
}

// ── Loading alert helper ─────────────────────────────────────────
function showLoading(title, text) {
    Swal.fire({
        title,
        text,
        allowOutsideClick: false,
        allowEscapeKey: false,
        didOpen: () => Swal.showLoading()
    });
}

// ── CREATE BACKUP ────────────────────────────────────────────────
function createBackup() {
    Swal.fire({
        icon: 'question',
        title: <?= json_encode(t('Generate Backup?')) ?>,
        text: <?= json_encode(t('A full snapshot of the current database will be created.')) ?>,
        showCancelButton: true,
        confirmButtonText: <?= json_encode(t('Yes, generate it')) ?>,
        cancelButtonText: <?= json_encode(t('Cancel')) ?>
    }).then(result => {
        if (!result.isConfirmed) return;
        showLoading(<?= json_encode(t('Creating Backup…')) ?>, <?= json_encode(t('Please wait, this may take a moment.')) ?>);
        backupPost({ action: 'create_backup' })
            .then(res => {
                if (res.success) {
                    Swal.fire({
                        icon: 'success',
                        title: <?= json_encode(t('Backup Created')) ?>,
                        html: `<p>${res.message}</p><p class="text-muted small mb-0"><strong>${res.filename}</strong> &mdash; ${res.size}</p>`,
                        confirmButtonText: <?= json_encode(t('OK')) ?>
                    }).then(() => location.reload());
                } else {
                    Swal.fire({ icon: 'error', title: <?= json_encode(t('Failed')) ?>, text: res.message });
                }
            })
            .catch(() => Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: <?= json_encode(t('An unexpected error occurred.')) ?> }));
    });
}

// ── RESTORE FROM EXISTING BACKUP ────────────────────────────────
function restoreBackup(filename) {
    // Scheduled 6-hourly snapshots (auto_snapshot_*.zip) hold the database only.
    const isZip = filename.toLowerCase().endsWith('.zip') && !filename.startsWith('auto_snapshot_');
    const scopeNote = isZip
        ? <?= json_encode(t('This will restore the database AND all uploaded files.')) ?>
        : <?= json_encode(t('This will restore the database only (uploaded files are not included in .sql backups).')) ?>;
    Swal.fire({
        icon: 'warning',
        title: <?= json_encode(t('Restore Backup?')) ?>,
        html: `<p>${<?= json_encode(t('You are about to restore:')) ?>}</p>
               <p class="fw-bold text-dark">${filename}</p>
               <p class="text-muted small mb-1">${scopeNote}</p>
               <p class="text-danger mb-0"><i class="bi bi-exclamation-triangle-fill me-1"></i>
               ${<?= json_encode(t('This will')) ?>} <strong>${<?= json_encode(t('overwrite all current data')) ?>}</strong>. ${<?= json_encode(t('This action cannot be undone.')) ?>}</p>`,
        showCancelButton: true,
        confirmButtonText: <?= json_encode(t('Yes, restore it')) ?>,
        confirmButtonColor: '#dc3545',
        cancelButtonText: <?= json_encode(t('Cancel')) ?>,
        reverseButtons: true
    }).then(result => {
        if (!result.isConfirmed) return;
        showLoading(<?= json_encode(t('Restoring Database…')) ?>, <?= json_encode(t('Please wait — do not close this page.')) ?>);
        backupPost({ action: 'restore_backup', filename })
            .then(res => {
                if (res.success) {
                    Swal.fire({
                        icon: 'success',
                        title: <?= json_encode(t('Restore Successful')) ?>,
                        text: res.message,
                        confirmButtonText: <?= json_encode(t('OK')) ?>
                    }).then(() => location.reload());
                } else {
                    Swal.fire({ icon: 'error', title: <?= json_encode(t('Restore Failed')) ?>, text: res.message });
                }
            })
            .catch(() => Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: <?= json_encode(t('An unexpected error occurred.')) ?> }));
    });
}

// ── UPLOAD & RESTORE ─────────────────────────────────────────────
function uploadRestore() {
    const fileInput = document.getElementById('uploadBackupFile');
    if (!fileInput.files.length) {
        Swal.fire({ icon: 'warning', title: <?= json_encode(t('No File Selected')) ?>, text: <?= json_encode(t('Please select a .sql backup file first.')) ?> });
        return;
    }
    const file = fileInput.files[0];
    const ext  = file.name.split('.').pop().toLowerCase();
    if (ext !== 'sql' && ext !== 'zip') {
        Swal.fire({ icon: 'error', title: <?= json_encode(t('Invalid File')) ?>, text: <?= json_encode(t('Only .zip (full backup) or .sql (database only) files are allowed.')) ?> });
        return;
    }

    const isZip = ext === 'zip';
    const scopeNote = isZip
        ? <?= json_encode(t('This will restore the database AND all uploaded files.')) ?>
        : <?= json_encode(t('This will restore the database only (uploaded files are not included in .sql backups).')) ?>;

    Swal.fire({
        icon: 'warning',
        title: <?= json_encode(t('Upload & Restore?')) ?>,
        html: `<p>${<?= json_encode(t('You are about to upload and restore:')) ?>}</p>
               <p class="fw-bold text-dark">${file.name}</p>
               <p class="text-muted small mb-1">${scopeNote}</p>
               <p class="text-danger mb-0"><i class="bi bi-exclamation-triangle-fill me-1"></i>
               ${<?= json_encode(t('This will')) ?>} <strong>${<?= json_encode(t('overwrite all current data')) ?>}</strong>. ${<?= json_encode(t('This action cannot be undone.')) ?>}</p>`,
        showCancelButton: true,
        confirmButtonText: <?= json_encode(t('Yes, upload & restore')) ?>,
        confirmButtonColor: '#dc3545',
        cancelButtonText: <?= json_encode(t('Cancel')) ?>,
        reverseButtons: true
    }).then(result => {
        if (!result.isConfirmed) return;
        showLoading(<?= json_encode(t('Uploading & Restoring…')) ?>, <?= json_encode(t('Please wait — do not close this page.')) ?>);
        const fd = new FormData();
        fd.append('action', 'upload_restore');
        fd.append('backup_file', file);
        backupPost(fd, true)
            .then(res => {
                if (res.success) {
                    Swal.fire({
                        icon: 'success',
                        title: <?= json_encode(t('Restore Successful')) ?>,
                        text: res.message,
                        confirmButtonText: <?= json_encode(t('OK')) ?>
                    }).then(() => location.reload());
                } else {
                    Swal.fire({ icon: 'error', title: <?= json_encode(t('Restore Failed')) ?>, text: res.message });
                }
            })
            .catch(() => Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: <?= json_encode(t('An unexpected error occurred.')) ?> }));
    });
}

// ── DELETE BACKUP ────────────────────────────────────────────────
function deleteBackup(filename, rowHash) {
    Swal.fire({
        icon: 'warning',
        title: <?= json_encode(t('Delete Backup?')) ?>,
        html: `<p class="fw-bold text-dark">${filename}</p><p class="mb-0">${<?= json_encode(t('This backup file will be permanently deleted.')) ?>}</p>`,
        showCancelButton: true,
        confirmButtonText: <?= json_encode(t('Delete')) ?>,
        confirmButtonColor: '#dc3545',
        cancelButtonText: <?= json_encode(t('Cancel')) ?>,
        reverseButtons: true
    }).then(result => {
        if (!result.isConfirmed) return;
        backupPost({ action: 'delete_backup', filename })
            .then(res => {
                if (res.success) {
                    const row = document.getElementById('row-' + rowHash);
                    if (row) row.remove();
                    Swal.fire({ icon: 'success', title: <?= json_encode(t('Deleted')) ?>, text: res.message, timer: 1800, showConfirmButton: false });
                } else {
                    Swal.fire({ icon: 'error', title: <?= json_encode(t('Failed')) ?>, text: res.message });
                }
            })
            .catch(() => Swal.fire({ icon: 'error', title: <?= json_encode(t('Error')) ?>, text: <?= json_encode(t('An unexpected error occurred.')) ?> }));
    });
}
</script>

<?php settingsAdminShellClose(); ?>
<?php
require_once __DIR__ . '/../../../footer.php';
ob_end_flush();
?>
