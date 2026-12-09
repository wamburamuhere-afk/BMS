<?php
// Digital Stamp — stamp an uploaded document with a company stamp, and the
// history of stamped documents (digital_stamp_plan.md §7.3, §7.4).
// Rights: core/digital_stamp.php. The stamping screen is built in Phase 3,
// the history in Phase 5.
ob_start();
$page_title = 'Digital Stamp';
require_once __DIR__ . '/../../../roots.php';
require_once ROOT_DIR . '/core/digital_stamp.php';
autoEnforcePermission('digital_stamp');
includeHeader();

// Fresh checks, after header.php.
$canStamp   = dstCanStamp();
$canLibrary = dstCanSeeLibrary();
?>
<div class="container-fluid mt-3" id="dstPage">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2 dst-head">
        <div>
            <h4 class="mb-0"><i class="bi bi-patch-check text-primary me-2"></i><?= t('Digital Stamp') ?></h4>
            <small class="text-muted"><?= t('Stamp a document with your company stamp, then download it') ?></small>
        </div>
        <?php if ($canLibrary): ?>
        <a class="btn btn-outline-primary" href="<?= getUrl('documents/stamp_library') ?>"><i class="bi bi-collection me-1"></i><?= t('Stamp Library') ?></a>
        <?php endif; ?>
    </div>

    <ul class="nav nav-tabs mb-3" role="tablist">
        <?php if ($canStamp): ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="tab-stamp" data-bs-toggle="tab" data-bs-target="#pane-stamp" type="button" role="tab"><i class="bi bi-file-earmark-arrow-up me-1"></i><?= t('Stamp a Document') ?></button>
        </li>
        <?php endif; ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $canStamp ? '' : ' active' ?>" id="tab-history" data-bs-toggle="tab" data-bs-target="#pane-history" type="button" role="tab"><i class="bi bi-clock-history me-1"></i><?= t('Stamped Documents') ?></button>
        </li>
    </ul>

    <div class="tab-content">
        <?php if ($canStamp): ?>
        <div class="tab-pane fade show active" id="pane-stamp" role="tabpanel"></div>
        <?php endif; ?>
        <div class="tab-pane fade<?= $canStamp ? '' : ' show active' ?>" id="pane-history" role="tabpanel"></div>
    </div>
</div>
<?php includeFooter(); ?>
