<?php
// Digital Stamp — stamp an uploaded document with a company stamp, and the
// history of stamped documents (digital_stamp_plan.md §7.3, §7.4).
// Rights: core/digital_stamp.php. Stamping screen: assets/js/digital_stamp.js
// (placement maths shared with the server: assets/js/digital_stamp_geom.js).
// History tab + "Check a copy": assets/js/digital_stamp_history.js, api/stamp/history.php.
ob_start();
$page_title = 'Digital Stamp';
require_once __DIR__ . '/../../../roots.php';
require_once ROOT_DIR . '/core/digital_stamp.php';
autoEnforcePermission('digital_stamp');
includeHeader();

// Fresh checks, after header.php.
$canStamp   = dstCanStamp();
$canLibrary = dstCanSeeLibrary();
$canResize  = dstCanResize();
$canAll     = dstCanSeeAllHistory();
$canVerify  = dstCanVerify();
$openHistory = !$canStamp || (($_GET['tab'] ?? '') === 'history');
$asset = static fn(string $p) => getUrl($p) . '?v=' . (int)@filemtime(ROOT_DIR . '/' . $p);
?>
<style>
    #dstPage .dst-drop, #dshCheckDrop { border: 2px dashed #b6c6e3; border-radius: .75rem; background: #f8fbff; padding: 2.5rem 1rem; text-align: center; transition: background .15s, border-color .15s; }
    #dstPage .dst-drop.over, #dshCheckDrop.over { background: #e7f0ff; border-color: #0d6efd; }
    #dstPage .dst-drop i.bi, #dshCheckDrop i.bi { font-size: 2.6rem; color: #0d6efd; }
    #dstViewer { background: #e9edf3; border-radius: .5rem; overflow: auto; height: calc(100vh - 260px); min-height: 360px; position: relative; }
    #dstPageWrap { position: relative; margin: 12px auto; box-shadow: 0 2px 10px rgba(0,0,0,.18); background: #fff; }
    #dstPageWrap canvas { display: block; width: 100%; height: 100%; }
    #dstOverlay { position: absolute; inset: 0; overflow: hidden; }
    .dst-mark { position: absolute; touch-action: none; user-select: none; cursor: pointer; }
    .dst-mark img.dst-ink { width: 100%; height: 100%; display: block; mix-blend-mode: multiply; pointer-events: none; -webkit-user-drag: none; }
    .dst-mark .dst-date { position: absolute; display: flex; align-items: center; justify-content: center; white-space: nowrap; overflow: hidden;
        font-family: "Courier New", Courier, monospace; font-weight: 700; mix-blend-mode: multiply; pointer-events: none; line-height: 1; }
    .dst-mark.other { opacity: .55; }
    .dst-mark.active { outline: 2px dashed #0d6efd; outline-offset: 2px; cursor: move; }
    .dst-mark .dst-handle { display: none; position: absolute; right: -11px; bottom: -11px; width: 22px; height: 22px; border-radius: 50%; background: #0d6efd; border: 2px solid #fff; box-shadow: 0 1px 4px rgba(0,0,0,.3); touch-action: none; cursor: nwse-resize; }
    .dst-mark.active.resizable .dst-handle { display: block; }
    .dst-sig { position: absolute; pointer-events: none; mix-blend-mode: multiply; }
    #dstThumbs { display: flex; gap: 8px; overflow-x: auto; padding: 6px 2px; }
    #dstThumbs .dst-thumb { flex: 0 0 auto; width: 74px; cursor: pointer; text-align: center; font-size: .72rem; color: #6c757d; position: relative; }
    #dstThumbs .dst-thumb .dst-tbox { background: #fff; border: 2px solid #dee2e6; border-radius: 4px; min-height: 60px; display: flex; align-items: center; justify-content: center; overflow: hidden; }
    #dstThumbs .dst-thumb canvas { display: block; max-width: 100%; }
    #dstThumbs .dst-thumb.on .dst-tbox { border-color: #0d6efd; }
    #dstThumbs .dst-thumb.on { color: #0d6efd; font-weight: 700; }
    #dstThumbs .dst-thumb .dst-dot { position: absolute; top: 4px; right: 6px; width: 10px; height: 10px; border-radius: 50%; background: #0d6efd; border: 2px solid #fff; display: none; }
    #dstThumbs .dst-thumb.has .dst-dot { display: block; }
    #dstPosGrid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 6px; max-width: 168px; }
    #dstPosGrid .btn { min-width: 0 !important; padding: .35rem 0; font-size: 1rem; }
    #dstMarks .list-group-item.active-mark { border-left: 4px solid #0d6efd; background: #f3f8ff; }
    #dstMarks .btn { min-width: 0 !important; }
    #dstPage .dst-tool .btn { min-width: 0 !important; }
    #dstBar { display: none; }
    #dshTable td { vertical-align: middle; }
    #dstTabs .nav-link:hover { color: var(--bs-primary) !important; }   /* global .nav-link:hover is white (top menu) */
    #dshTable-mobile-controls { display: none !important; }   /* phone cards: our Search box searches the whole history */
    #dshDetails code, #dshCheckResult code { word-break: break-all; font-size: .75rem; }
    #pane-history .btn, #dshDetails .btn { min-width: 0 !important; }
    @media (min-width: 992px) {
        #dstThumbs { flex-direction: column; overflow-x: hidden; overflow-y: auto; height: calc(100vh - 260px); min-height: 360px; align-items: center; }
        #dstPanel { position: sticky; top: 70px; }
        #dstPanel .offcanvas-body { max-height: calc(100vh - 150px); overflow-y: auto; }
    }
    @media (max-width: 991.98px) {
        #dstViewer { height: 62vh; min-height: 300px; }
        #dstBar.show { display: flex; position: fixed; left: 0; right: 0; bottom: 0; z-index: 1035; background: #fff; border-top: 1px solid #dee2e6;
            box-shadow: 0 -2px 10px rgba(0,0,0,.1); padding: 8px 10px calc(8px + env(safe-area-inset-bottom, 0px)); gap: 8px; }
        #dstBar .btn { flex: 1; min-width: 0 !important; }
        #dstPage.has-bar { padding-bottom: 90px; }
        #dstPanel.offcanvas-lg { max-height: 78vh; height: auto; border-radius: 16px 16px 0 0; }
    }
</style>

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

    <ul class="nav nav-tabs mb-3" id="dstTabs" role="tablist">
        <?php if ($canStamp): ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $openHistory ? '' : ' active' ?>" id="tab-stamp" data-bs-toggle="tab" data-bs-target="#pane-stamp" type="button" role="tab"><i class="bi bi-file-earmark-arrow-up me-1"></i><?= t('Stamp a Document') ?></button>
        </li>
        <?php endif; ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $openHistory ? ' active' : '' ?>" id="tab-history" data-bs-toggle="tab" data-bs-target="#pane-history" type="button" role="tab"><i class="bi bi-clock-history me-1"></i><?= t('Stamped Documents') ?></button>
        </li>
    </ul>

    <div class="tab-content">
        <?php if ($canStamp): ?>
        <div class="tab-pane fade<?= $openHistory ? '' : ' show active' ?>" id="pane-stamp" role="tabpanel">

            <!-- Loading the stamps this user may use -->
            <div id="dstLoading" class="text-center text-muted py-5"><span class="spinner-border spinner-border-sm me-2"></span><?= t('Loading…') ?></div>

            <!-- No stamp available -->
            <div id="dstNoStamp" class="d-none text-center py-5">
                <i class="bi bi-patch-question fs-1 text-muted d-block mb-2"></i>
                <div class="fw-semibold"><?= t('No stamp is available to you yet.') ?></div>
                <div class="text-muted small mb-3"><?= $canLibrary ? t('Add your company stamp in the Stamp Library first.') : t('Ask an administrator to add a stamp, or to let you use one.') ?></div>
                <?php if ($canLibrary): ?>
                <a class="btn btn-primary" href="<?= getUrl('documents/stamp_library') ?>"><i class="bi bi-collection me-1"></i><?= t('Stamp Library') ?></a>
                <?php endif; ?>
            </div>

            <!-- Step 1: choose the document -->
            <div id="dstStep1" class="d-none">
                <div class="dst-drop" id="dstDrop">
                    <i class="bi bi-file-earmark-arrow-up d-block mb-2"></i>
                    <div class="fw-semibold mb-1"><?= t('Choose the document to stamp') ?></div>
                    <div class="text-muted small mb-3"><?= t('PDF, JPG or PNG — up to 25 MB and 300 pages. Word files: save as PDF first.') ?></div>
                    <label class="btn btn-primary fw-bold mb-0" for="dstFile"><i class="bi bi-folder2-open me-1"></i><?= t('Choose file') ?></label>
                    <input type="file" id="dstFile" class="d-none" accept=".pdf,application/pdf,.jpg,.jpeg,image/jpeg,.png,image/png">
                    <div class="small text-muted mt-2 d-none d-lg-block"><?= t('or drop it here') ?></div>
                    <div id="dstOpening" class="small text-primary mt-3 d-none"><span class="spinner-border spinner-border-sm me-1"></span><?= t('Opening the document…') ?></div>
                </div>
            </div>

            <!-- Step 2: place the stamp(s) -->
            <div id="dstStep2" class="d-none">
                <div class="row g-3">
                    <div class="col-12 col-lg-2 order-2 order-lg-1">
                        <div id="dstThumbs" aria-label="<?= t('Pages') ?>"></div>
                    </div>
                    <div class="col-12 col-lg-7 order-1 order-lg-2">
                        <div class="d-flex align-items-center gap-2 mb-2 flex-wrap dst-tool">
                            <div class="text-truncate fw-semibold me-auto small" id="dstDocName" style="max-width: 60%"></div>
                            <div class="btn-group btn-group-sm" role="group">
                                <button class="btn btn-outline-secondary" id="dstPrev" aria-label="<?= t('Previous page') ?>"><i class="bi bi-chevron-left"></i></button>
                                <span class="btn btn-outline-secondary disabled" id="dstPageNo">1 / 1</span>
                                <button class="btn btn-outline-secondary" id="dstNextPg" aria-label="<?= t('Next page') ?>"><i class="bi bi-chevron-right"></i></button>
                            </div>
                            <div class="btn-group btn-group-sm" role="group">
                                <button class="btn btn-outline-secondary" id="dstZoomOut" aria-label="<?= t('Zoom out') ?>"><i class="bi bi-zoom-out"></i></button>
                                <button class="btn btn-outline-secondary" id="dstZoomFit"><?= t('Fit') ?></button>
                                <button class="btn btn-outline-secondary" id="dstZoomIn" aria-label="<?= t('Zoom in') ?>"><i class="bi bi-zoom-in"></i></button>
                            </div>
                        </div>
                        <div id="dstViewer">
                            <div id="dstPageWrap"><canvas id="dstCanvas"></canvas><div id="dstOverlay"></div></div>
                        </div>
                        <div class="small text-muted mt-1"><i class="bi bi-hand-index me-1"></i><?= $canResize ? t('Drag the stamp to move it. Drag the round handle to resize it.') : t('Drag the stamp to move it.') ?></div>
                    </div>
                    <div class="col-12 col-lg-3 order-3">
                        <div class="offcanvas-lg offcanvas-bottom" tabindex="-1" id="dstPanel" aria-labelledby="dstPanelTitle">
                            <div class="offcanvas-header border-bottom py-2">
                                <h6 class="offcanvas-title fw-bold" id="dstPanelTitle"><i class="bi bi-sliders me-1"></i><?= t('Stamp settings') ?></h6>
                                <button type="button" class="btn-close" data-bs-dismiss="offcanvas" data-bs-target="#dstPanel" aria-label="<?= t('Close') ?>"></button>
                            </div>
                            <div class="offcanvas-body d-block p-3 p-lg-0">
                                <div class="mb-3">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="fw-semibold small"><?= t('Stamps on this document') ?></span>
                                        <button class="btn btn-sm btn-outline-primary" id="dstAddMark"><i class="bi bi-plus-lg me-1"></i><?= t('Add another') ?></button>
                                    </div>
                                    <div class="list-group small" id="dstMarks"></div>
                                </div>

                                <div id="dstEditor">
                                    <div class="mb-3">
                                        <label class="form-label small fw-semibold" for="dstStampSel"><?= t('Stamp') ?></label>
                                        <select id="dstStampSel" class="form-select form-select-sm" style="width:100%"></select>
                                    </div>
                                    <div class="mb-3" id="dstNotHere" style="display:none">
                                        <div class="alert alert-light border small py-2 mb-0 d-flex align-items-center gap-2">
                                            <i class="bi bi-info-circle text-primary"></i><span class="flex-grow-1" id="dstNotHereTxt"></span>
                                            <button class="btn btn-sm btn-primary" id="dstGoTo"><?= t('Show') ?></button>
                                        </div>
                                    </div>
                                    <div class="mb-3">
                                        <div class="small fw-semibold mb-1"><?= t('Position') ?></div>
                                        <div id="dstPosGrid">
                                            <?php foreach (['tl' => 'bi-arrow-up-left', 'tc' => 'bi-arrow-up', 'tr' => 'bi-arrow-up-right', 'ml' => 'bi-arrow-left', 'c' => 'bi-record-circle', 'mr' => 'bi-arrow-right', 'bl' => 'bi-arrow-down-left', 'bc' => 'bi-arrow-down', 'br' => 'bi-arrow-down-right'] as $pos => $icon): ?>
                                            <button type="button" class="btn btn-outline-secondary" data-pos="<?= $pos ?>" aria-label="<?= $pos ?>"><i class="bi <?= $icon ?>"></i></button>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                    <div class="mb-3">
                                        <?php if ($canResize): ?>
                                        <label class="form-label small fw-semibold" for="dstWidth"><?= t('Width (mm)') ?></label>
                                        <div class="input-group input-group-sm">
                                            <input type="number" class="form-control" id="dstWidth" min="10" max="200" step="0.5">
                                            <button class="btn btn-outline-secondary" id="dstWidthReset" type="button"><?= t('Real size') ?></button>
                                        </div>
                                        <?php endif; ?>
                                        <div class="small text-muted mt-1" id="dstSizeTxt"></div>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label small fw-semibold mb-0" for="dstTilt"><?= t('Tilt') ?>: <span id="dstTiltVal">-3</span>°</label>
                                        <input type="range" class="form-range" id="dstTilt" min="-10" max="10" step="1" value="-3">
                                    </div>
                                    <div class="mb-3">
                                        <div class="small fw-semibold mb-1"><?= t('Ink strength') ?></div>
                                        <div class="btn-group btn-group-sm w-100" role="group" id="dstInk">
                                            <input type="radio" class="btn-check" name="dstInkLv" id="dstInkLight" value="light"><label class="btn btn-outline-primary" for="dstInkLight"><?= t('Light') ?></label>
                                            <input type="radio" class="btn-check" name="dstInkLv" id="dstInkNormal" value="normal" checked><label class="btn btn-outline-primary" for="dstInkNormal"><?= t('Normal') ?></label>
                                            <input type="radio" class="btn-check" name="dstInkLv" id="dstInkFirm" value="firm"><label class="btn btn-outline-primary" for="dstInkFirm"><?= t('Firm') ?></label>
                                        </div>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label small fw-semibold" for="dstPagesMode"><?= t('Pages') ?></label>
                                        <select class="form-select form-select-sm" id="dstPagesMode">
                                            <option value="this"><?= t('This page') ?></option>
                                            <option value="all"><?= t('All pages') ?></option>
                                            <option value="first"><?= t('First page') ?></option>
                                            <option value="last"><?= t('Last page') ?></option>
                                            <option value="custom"><?= t('Choose pages…') ?></option>
                                        </select>
                                        <input type="text" class="form-control form-control-sm mt-2 d-none" id="dstPagesCustom" placeholder="<?= t('e.g. 1, 3, 5-7') ?>" inputmode="numeric" autocomplete="off">
                                        <div class="small mt-1" id="dstPagesTxt"></div>
                                    </div>
                                    <div class="mb-3" id="dstDateWrap">
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" id="dstDateOn">
                                            <label class="form-check-label small fw-semibold" for="dstDateOn"><?= t('Write the date in the stamp') ?></label>
                                        </div>
                                        <input type="date" class="form-control form-control-sm mt-2" id="dstDate">
                                    </div>
                                    <div class="mb-3" id="dstSigWrap">
                                        <label class="form-label small fw-semibold" for="dstSig"><?= t('My signature over the stamp') ?></label>
                                        <select class="form-select form-select-sm" id="dstSig"><option value=""><?= t('No signature') ?></option></select>
                                        <div class="small text-muted mt-1 d-none" id="dstNoSig"><?= t('You have no saved signature. Save one in E-Signature to use it here.') ?></div>
                                    </div>
                                </div>

                                <div class="d-none d-lg-grid gap-2 mt-2">
                                    <button class="btn btn-primary fw-bold" id="dstGo"><i class="bi bi-patch-check me-1"></i><?= t('Stamp document') ?></button>
                                    <button class="btn btn-outline-secondary" id="dstRestart"><i class="bi bi-arrow-counterclockwise me-1"></i><?= t('Choose another file') ?></button>
                                </div>
                                <div class="d-grid d-lg-none mt-2">
                                    <button class="btn btn-outline-secondary btn-sm" id="dstRestartM"><i class="bi bi-arrow-counterclockwise me-1"></i><?= t('Choose another file') ?></button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Step 3: done -->
            <div id="dstStep3" class="d-none">
                <div class="card border-0 shadow-sm mx-auto" style="max-width: 520px">
                    <div class="card-body text-center p-4">
                        <i class="bi bi-check-circle-fill text-success" style="font-size: 3rem"></i>
                        <h5 class="mt-2 mb-1"><?= t('Document stamped') ?></h5>
                        <div class="text-muted small mb-1" id="dstDoneName"></div>
                        <div class="small mb-3"><?= t('Reference') ?>: <span class="fw-semibold" id="dstDoneRef"></span></div>
                        <div class="d-grid gap-2">
                            <a class="btn btn-primary fw-bold" id="dstDownload" href="#"><i class="bi bi-download me-1"></i><?= t('Download stamped copy') ?></a>
                            <button class="btn btn-outline-primary" id="dstAnother"><i class="bi bi-plus-circle me-1"></i><?= t('Stamp another document') ?></button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Phone: sticky action bar (above the app's bottom menu when it is shown) -->
            <div id="dstBar" class="d-lg-none">
                <button class="btn btn-outline-primary" type="button" data-bs-toggle="offcanvas" data-bs-target="#dstPanel"><i class="bi bi-sliders me-1"></i><?= t('Settings') ?></button>
                <button class="btn btn-primary fw-bold" type="button" id="dstGoM"><i class="bi bi-patch-check me-1"></i><?= t('Stamp document') ?></button>
            </div>
        </div>
        <?php endif; ?>
        <div class="tab-pane fade<?= $openHistory ? ' show active' : '' ?>" id="pane-history" role="tabpanel">
            <div class="card border-0 shadow-sm">
                <div class="card-body pb-2">
                    <div class="row g-2 align-items-end">
                        <div class="col-6 col-md-3 col-xl-2">
                            <label class="form-label small mb-1" for="dshPeriod"><?= t('Period') ?></label>
                            <select class="form-select form-select-sm" id="dshPeriod">
                                <option value="all"><?= t('All time') ?></option>
                                <option value="today"><?= t('Today') ?></option>
                                <option value="7d"><?= t('Last 7 days') ?></option>
                                <option value="30d"><?= t('Last 30 days') ?></option>
                                <option value="month"><?= t('This month') ?></option>
                                <option value="custom"><?= t('Choose dates…') ?></option>
                            </select>
                        </div>
                        <div class="col-6 col-md-3 col-xl-2 dsh-custom d-none">
                            <label class="form-label small mb-1" for="dshFrom"><?= t('From') ?></label>
                            <input type="date" class="form-control form-control-sm" id="dshFrom">
                        </div>
                        <div class="col-6 col-md-3 col-xl-2 dsh-custom d-none">
                            <label class="form-label small mb-1" for="dshTo"><?= t('To') ?></label>
                            <input type="date" class="form-control form-control-sm" id="dshTo">
                        </div>
                        <div class="col-6 col-md-3 col-xl-2">
                            <label class="form-label small mb-1" for="dshStamp"><?= t('Stamp') ?></label>
                            <select class="form-select form-select-sm" id="dshStamp"><option value=""><?= t('All stamps') ?></option></select>
                        </div>
                        <?php if ($canAll): ?>
                        <div class="col-6 col-md-3 col-xl-2">
                            <label class="form-label small mb-1" for="dshUser"><?= t('Stamped by') ?></label>
                            <select class="form-select form-select-sm" id="dshUser"><option value=""><?= t('Everyone') ?></option></select>
                        </div>
                        <?php endif; ?>
                        <div class="col-12 col-md-6 col-xl">
                            <label class="form-label small mb-1" for="dshSearch"><?= t('Search') ?></label>
                            <input type="search" class="form-control form-control-sm" id="dshSearch" placeholder="<?= htmlspecialchars(t('Reference, document, stamp or person')) ?>">
                        </div>
                        <?php if ($canVerify): ?>
                        <div class="col-12 col-md-auto">
                            <button class="btn btn-sm btn-outline-primary w-100" type="button" id="dshCheckAny"><i class="bi bi-shield-check me-1"></i><?= t('Check a copy') ?></button>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="card-body pt-0 px-0 px-md-3">
                    <div class="table-responsive">
                    <table class="table table-hover align-middle w-100 mb-0" id="dshTable" data-actions-dropdown>
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th><?= t('Reference') ?></th>
                                <th><?= t('Document') ?></th>
                                <th><?= t('Stamps') ?></th>
                                <th class="text-center"><?= t('Pages') ?></th>
                                <th><?= t('Stamped by') ?></th>
                                <th><?= t('Date') ?></th>
                                <th class="text-end"><?= t('Actions') ?></th>
                            </tr>
                        </thead>
                        <tbody></tbody>
                    </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Details of one stamped document -->
<div class="modal fade" id="dshDetails" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-file-earmark-check me-2 text-primary"></i><span id="dshDTitle"><?= t('Stamped document') ?></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <div class="modal-body" id="dshDBody"></div>
            <div class="modal-footer flex-wrap" id="dshDFoot"></div>
        </div>
    </div>
</div>

<?php if ($canVerify): ?>
<!-- Check a copy -->
<div class="modal fade" id="dshCheck" tabindex="-1" aria-hidden="true" data-no-autoclose="true">
    <div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-shield-check me-2 text-primary"></i><?= t('Check a copy') ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= htmlspecialchars(t('Close')) ?>"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted mb-2" id="dshCheckFor"></p>
                <p class="small mb-3"><?= t('Choose a file someone gave you. BMS compares its fingerprint with the copies stamped here. The file is not kept.') ?></p>
                <label class="dst-drop d-block mb-0" id="dshCheckDrop" for="dshCheckFile" style="cursor:pointer;padding:1.5rem 1rem">
                    <i class="bi bi-file-earmark-arrow-up d-block mb-1"></i>
                    <span class="fw-semibold"><?= t('Choose file') ?></span> <span class="text-muted small"><?= t('or drop it here') ?></span>
                    <div class="small text-muted mt-1" id="dshCheckName"></div>
                </label>
                <input type="file" id="dshCheckFile" class="d-none" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png">
                <div id="dshCheckResult" class="mt-3"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal"><?= t('Close') ?></button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script src="<?= $asset('assets/js/digital_stamp_history.js') ?>"></script>
<script>
window.DSH_CFG = {
    api: <?= json_encode(buildUrl('api/stamp/history.php')) ?>,
    canAll: <?= $canAll ? 'true' : 'false' ?>,
    canVerify: <?= $canVerify ? 'true' : 'false' ?>,
    T: {
        empty: <?= tj('No stamped documents yet.') ?>,
        none: <?= tj('No matching stamped documents.') ?>,
        loading: <?= tj('Loading…') ?>,
        download: <?= tj('Download stamped copy') ?>,
        original: <?= tj('Download original') ?>,
        details: <?= tj('Details') ?>,
        check: <?= tj('Check a copy') ?>,
        you: <?= tj('You') ?>,
        pages1: <?= tj('1 page') ?>, pagesN: <?= tj('%1 pages') ?>,
        pagesLabel: <?= tj('Pages') ?>, page: <?= tj('Page') ?>, stamp: <?= tj('Stamp') ?>, size: <?= tj('Size') ?>, tilt: <?= tj('Tilt') ?>,
        ink: <?= tj('Ink') ?>, date: <?= tj('Date') ?>, signature: <?= tj('Signature') ?>, yes: <?= tj('Yes') ?>, no: <?= tj('No') ?>,
        reference: <?= tj('Reference') ?>, document: <?= tj('Document') ?>, stampedBy: <?= tj('Stamped by') ?>, stampedOn: <?= tj('Stamped on') ?>,
        placements: <?= tj('Stamps placed') ?>,
        fingerprints: <?= tj('Fingerprints (SHA-256)') ?>,
        fpStamped: <?= tj('Stamped copy') ?>, fpOriginal: <?= tj('Original') ?>,
        fpHelp: <?= tj('A fingerprint changes completely if even one character of the file changes. "Check a copy" compares it.') ?>,
        missing: <?= tj('This file is no longer on the server.') ?>,
        checkFor: <?= tj('Compared with %1 — %2') ?>,
        checking: <?= tj('Checking…') ?>,
        okTitle: <?= tj('This is exactly the stamped copy') ?>,
        okText: <?= tj('Stamped on %1 by %2 (%3, %4).') ?>,
        origTitle: <?= tj('This is the original, before stamping') ?>,
        origText: <?= tj('It was stamped on %1 by %2 (%3, %4) — this file does not carry the stamp.') ?>,
        diffTitle: <?= tj('This file is different from what was stamped') ?>,
        diffText: <?= tj('It does not match the stamped copy on record. Even a copy that was printed, scanned or saved again counts as different — compare it by eye with the stamped copy.') ?>,
        diffAny: <?= tj('No document stamped here matches this file. Even a copy that was printed, scanned or saved again counts as different.') ?>,
        openRecord: <?= tj('Download the stamped copy on record') ?>,
        tooBig: <?= tj('The file is larger than 30 MB.') ?>,
        error: <?= tj('Something went wrong. Please try again.') ?>
    }
};
</script>

<?php if ($canStamp): ?>
<script src="<?= $asset('assets/js/pdf.min.js') ?>"></script>
<script src="<?= $asset('assets/js/interact.min.js') ?>"></script>
<script src="<?= $asset('assets/js/digital_stamp_geom.js') ?>"></script>
<script>
window.DST_CFG = {
    libraryApi: <?= json_encode(buildUrl('api/stamp/library.php')) ?>,
    stampApi: <?= json_encode(buildUrl('api/stamp/stamp.php')) ?>,
    worker: <?= json_encode($asset('assets/js/pdf.worker.min.js')) ?>,
    canResize: <?= $canResize ? 'true' : 'false' ?>,
    userId: <?= (int)$_SESSION['user_id'] ?>,
    maxBytes: <?= 25 * 1024 * 1024 ?>,
    maxPages: 300,
    T: {
        tooBig: <?= tj('The file is larger than 25 MB.') ?>,
        tooManyPages: <?= tj('The document has more than 300 pages. Split it, then stamp each part.') ?>,
        wordFile: <?= tj('Word and Excel files cannot be stamped. Save the document as PDF first.') ?>,
        badType: <?= tj('Choose a PDF, JPG or PNG file.') ?>,
        password: <?= tj('This PDF is protected with a password. Remove the password, then upload it again.') ?>,
        damaged: <?= tj('This file could not be opened. It may be damaged.') ?>,
        locked: <?= tj('This PDF is locked against changes. Save an unlocked copy (for example with Print to PDF), then upload it.') ?>,
        signedPdf: <?= tj('This PDF has a digital signature. Stamping changes the file, so that signature will no longer be valid.') ?>,
        stampAnyway: <?= tj('Stamp anyway') ?>,
        page: <?= tj('Page') ?>,
        pagesEmpty: <?= tj('Type the page numbers, e.g. 1, 3, 5-7.') ?>,
        pagesFormat: <?= tj('Use page numbers and ranges only, e.g. 1, 3, 5-7.') ?>,
        pagesRange: <?= tj('This document has %1 pages.') ?>,
        onPages: <?= tj('On page(s): %1') ?>,
        onPagesN: <?= tj('%1 pages') ?>,
        thisPage: <?= tj('This page (%1)') ?>,
        notHere: <?= tj('This stamp is on page %1.') ?>,
        notHereMany: <?= tj('This stamp is not on this page.') ?>,
        size: <?= tj('Size: %1 × %2 mm') ?>,
        sizeFixed: <?= tj('Size: %1 × %2 mm (real size)') ?>,
        shrunk: <?= tj('Made smaller to fit this small page.') ?>,
        remove: <?= tj('Remove') ?>,
        addFirst: <?= tj('Add stamp') ?>, addMore: <?= tj('Add another') ?>,
        noMarks: <?= tj('Add at least one stamp.') ?>,
        fixPages: <?= tj('Check the pages of stamp %1.') ?>,
        fixDate: <?= tj('Choose the date for stamp %1.') ?>,
        stamping: <?= tj('Stamping…') ?>,
        error: <?= tj('Something went wrong. Please try again.') ?>,
        leave: <?= tj('Leave without stamping? The placed stamps will be lost.') ?>,
        restartQ: <?= tj('Choose another file?') ?>,
        yes: <?= tj('Yes') ?>, cancel: <?= tj('Cancel') ?>
    }
};
</script>
<script src="<?= $asset('assets/js/digital_stamp.js') ?>"></script>
<?php endif; ?>
<?php includeFooter(); ?>
