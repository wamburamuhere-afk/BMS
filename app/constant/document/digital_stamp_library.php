<?php
// Digital Stamp — the company's Stamp Library (digital_stamp_plan.md §7.2).
// Seeing it needs digital_stamp_manage (view); changing it needs edit.
// The library itself is built in Phase 2.
ob_start();
$page_title = 'Stamp Library';
require_once __DIR__ . '/../../../roots.php';
require_once ROOT_DIR . '/core/digital_stamp.php';
autoEnforcePermission('digital_stamp_manage');
includeHeader();

$canManage = dstCanManage();   // fresh, after header.php
?>
<div class="container-fluid mt-3" id="dstLibrary">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
        <div>
            <h4 class="mb-0"><i class="bi bi-collection text-primary me-2"></i><?= t('Stamp Library') ?></h4>
            <small class="text-muted"><?= t('Your company stamps, ready to use on documents') ?></small>
        </div>
        <a class="btn btn-outline-secondary" href="<?= getUrl('digital_stamp') ?>"><i class="bi bi-arrow-left me-1"></i><?= t('Digital Stamp') ?></a>
    </div>
    <div id="dstStampGrid" class="row g-3"></div>
</div>
<?php includeFooter(); ?>
