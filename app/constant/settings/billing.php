<?php
/**
 * Subscription — the company's own subscription with BJP. Company admins only, on its own subdomain.
 *
 *   My plan (front): the plan, what it includes, the running period (trial / paid / grace) with
 *   days left, and what needs the company's attention.
 *   Billing details: Plans (renew / change → a request BJP reviews), Invoices, Quotations,
 *   Payments, Contracts (sign), Requests. Invoices, quotations and payments are read-only;
 *   payments are recorded by BJP.
 */
require_once __DIR__ . '/../../../roots.php';
if (!isAdmin()) {
    header('Location: ' . getUrl('unauthorized'));
    exit();
}
$tenantId = function_exists('bmsCurrentTenantId') ? bmsCurrentTenantId() : null;

require_once __DIR__ . '/../../../core/support.php';
require_once __DIR__ . '/../../../core/feature_registry.php';
$__sup = supportSettings();
$__sup_tel = static fn(string $n): string => preg_replace('/[^0-9+]/', '', $n);

$page_title = 'Subscription';
require_once __DIR__ . '/../../../header.php';
?>
<style>
    .sb-hero { border: 1px solid #dbe4f3; border-radius: 16px; overflow: hidden; background: #fff; }
    .sb-hero .sb-left { padding: 26px 28px; }
    .sb-hero .sb-right { padding: 26px 28px; background: #e7f0ff; }
    .sb-eyebrow { font-size: .75rem; font-weight: 800; letter-spacing: 1.1px; text-transform: uppercase; color: #475569; }
    .sb-name { font-size: 2rem; font-weight: 800; letter-spacing: -.5px; line-height: 1.1; }
    .sb-days { font-size: 3.6rem; font-weight: 800; letter-spacing: -2px; line-height: 1; color: #052c65; font-variant-numeric: tabular-nums; }
    .sb-days-lbl { font-size: 1.05rem; font-weight: 700; color: #334155; }
    .sb-bar { height: 10px; background: #fff; border-radius: 5px; overflow: hidden; }
    .sb-bar > div { height: 100%; background: #0d6efd; border-radius: 5px; transition: width .6s; }
    .sb-kv { display: flex; justify-content: space-between; gap: 12px; font-size: .9rem; padding: 4px 0; }
    .sb-kv span { color: #475569; } .sb-kv b { text-align: right; }
    .sb-limit b { font-size: 1.35rem; font-weight: 800; display: block; line-height: 1.2; }
    .sb-limit span { font-size: .8rem; color: #475569; }
    .sb-note { background: #fff; border-radius: 10px; padding: 10px 12px; font-size: .82rem; color: #334155; }
    .sb-tile { border: 1px solid #dbe4f3; border-radius: 14px; padding: 14px 18px; background: #fff; height: 100%; cursor: pointer; text-align: left; width: 100%; }
    .sb-tile:hover, .sb-tile:focus-visible { border-color: #0d6efd; }
    .sb-tile .n { font-size: 1.6rem; font-weight: 800; line-height: 1.2; }
    .sb-tile.hot { border-color: #b6ccfe; } .sb-tile.hot .n { color: #0d6efd; }
    .sb-banner { border-radius: 12px; padding: 12px 16px; display: flex; gap: 12px; align-items: center; justify-content: space-between; flex-wrap: wrap; font-weight: 600; }
    .sb-banner.soon { background: #cfe2ff; color: #084298; }
    .sb-banner.over { background: #f8d7da; color: #842029; }
    .sb-badge { font-size: .72rem; font-weight: 800; padding: 4px 11px; border-radius: 20px; }
    /* Plans tab: step 1 = plan cards, step 2 = payment period + summary */
    .pl-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 250px), 1fr)); gap: 16px; }
    .pl-card { display: flex; flex-direction: column; gap: 14px; max-width: 460px; width: 100%; padding: 22px; background: #fff; border: 1px solid #dee2e6; border-radius: 16px; box-shadow: 0 1px 4px rgba(15,23,42,.07); }
    .pl-card.cur { border: 2px solid #0d6efd; padding: 21px; }
    .pl-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; min-height: 26px; }
    .pl-name { font-size: 1.25rem; font-weight: 700; margin: 0; overflow-wrap: anywhere; }
    .pl-chip { font-size: .75rem; font-weight: 600; padding: 3px 10px; border-radius: 20px; white-space: nowrap; background: #e7f0ff; color: #0a58ca; }
    .pl-chip.cur { background: #052c65; color: #fff; }
    .pl-price { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0 6px; }
    .pl-price b { font-size: 1.85rem; line-height: 1.2; font-variant-numeric: tabular-nums; }
    .pl-price span { font-size: .875rem; color: #566070; }
    .pl-btn { min-height: 46px; border-radius: 10px; font-weight: 600; }
    .pl-list { list-style: none; margin: 0; padding: 16px 0 0; border-top: 1px solid #e9ecef; display: grid; gap: 8px; font-size: .95rem; }
    .pl-list li { display: flex; gap: 8px; align-items: flex-start; }
    .pl-list i { color: #0d6efd; }
    .pl-more summary { cursor: pointer; color: #0a58ca; font-size: .9rem; font-weight: 600; padding: 4px 0; }
    .pl-more .pl-list { border-top: 0; padding-top: 8px; }
    .pl-pay { display: grid; grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr); gap: 24px 48px; align-items: start; max-width: 1240px; }
    .pl-terms { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
    .pl-term { display: flex; gap: 11px; align-items: flex-start; text-align: left; padding: 13px 14px; background: #fff; color: #212529; border: 1px solid #ced4da; border-radius: 12px; }
    .pl-term .ring { flex: none; width: 20px; height: 20px; margin-top: 2px; border-radius: 50%; border: 2px solid #868e96; background: #fff; }
    .pl-term.sel { background: #eaf2ff; border-color: #0d6efd; } .pl-term.sel .ring { border: 6px solid #0d6efd; }
    .pl-term:focus-visible { outline: 3px solid #052c65; outline-offset: 2px; }
    .pl-save { display: inline-block; font-size: .75rem; font-weight: 600; padding: 1px 8px; border-radius: 20px; background: #cfe2ff; color: #084298; white-space: nowrap; }
    .pl-sum { padding: 28px; border: 1px solid #dee2e6; border-radius: 18px; background: #fff; box-shadow: 0 6px 24px rgba(15,23,42,.09); display: grid; gap: 14px; }
    .pl-sum .kv { display: flex; justify-content: space-between; gap: 16px; } .pl-sum .kv span { color: #566070; } .pl-sum .kv b { text-align: right; }
    .pl-sum .tot { border-top: 1px solid #dee2e6; padding-top: 14px; align-items: baseline; } .pl-sum .tot b { font-size: 1.5rem; }
    .pl-hint { font-size: .82rem; line-height: 1.45; color: #566070; text-align: center; }
    .bl-new { background: #0d6efd; color: #fff; font-size: .65rem; }
    .bl-lines { font-size: .78rem; color: #6c757d; }
    .sb-tabs { flex-wrap: nowrap; overflow-x: auto; overflow-y: hidden; }
    .sb-tabs .nav-link { white-space: nowrap; }
    .sb-hide { display: none !important; }
    .sb-empty { text-align: center; color: #6c757d; padding: 28px 12px; border: 1px dashed #b6ccfe; border-radius: 12px; }
    @media (max-width: 991.98px) { .pl-pay { grid-template-columns: minmax(0, 1fr); } }
    @media (max-width: 767.98px) {
        .pl-card { padding: 18px; max-width: none; } .pl-card.cur { padding: 17px; }
        .pl-terms { grid-template-columns: minmax(0, 1fr); } .pl-sum { padding: 20px; }
    }
    @media (max-width: 991.98px) {
        .sb-hero .sb-left, .sb-hero .sb-right { padding: 20px; }
        .sb-name { font-size: 1.7rem; } .sb-days { font-size: 3.1rem; }
    }
</style>
<div class="container-fluid mt-4">
    <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2" style="position:sticky;top:0;z-index:1020;background:#fff;">
        <div>
            <button type="button" class="btn btn-link p-0 text-decoration-none small fw-semibold d-none" id="toPlan"><i class="bi bi-arrow-left me-1"></i><?= t('My plan') ?></button>
            <h4 class="mb-0"><i class="bi bi-credit-card-2-front text-primary me-2"></i><span id="pageTitle"><?= t('Subscription') ?></span></h4>
        </div>
<?php if ($tenantId !== null): ?>
        <button type="button" class="btn btn-outline-primary" id="toDetails"><i class="bi bi-receipt me-1"></i><?= t('Billing details') ?></button>
<?php endif; ?>
    </div>

<?php if ($tenantId === null): ?>
    <div class="alert alert-light border"><i class="bi bi-info-circle text-primary me-1"></i><?= t('Subscriptions are managed by the platform. Nothing to show on this installation.') ?></div>
<?php else: ?>
    <!-- ── My plan ─────────────────────────────────────────────────────── -->
    <div id="viewPlan">
        <div class="sb-banner d-none mb-3" id="sbBanner"><span id="sbBannerText"></span><button type="button" class="btn btn-primary btn-sm" data-go="plans" id="sbBannerBtn"></button></div>

        <div class="sb-hero mb-4">
            <div class="row g-0">
                <div class="col-lg-7 order-2 order-lg-1 sb-left d-flex flex-column gap-3">
                    <div class="sb-eyebrow" id="sbProduct">&nbsp;</div>
                    <div class="d-flex align-items-center gap-2 flex-wrap"><span class="sb-name" id="sbName"><?= t('Loading...') ?></span><span class="sb-badge" id="sbStatus"></span></div>
                    <p class="mb-0 text-body" id="sbDesc"></p>
                    <div class="row g-2 border-top pt-3" id="sbLimits"></div>
                    <div class="small text-muted d-none" id="sbModules"></div>
                    <div class="small d-none" id="sbItems"></div>
                    <div class="alert alert-light border small mb-0 d-none" id="sbScheduled"></div>
                    <div class="d-grid d-sm-flex gap-2 mt-1">
                        <button type="button" class="btn btn-primary px-4" data-go="plans" id="sbRenew"><i class="bi bi-arrow-repeat me-1"></i><?= t('Renew') ?></button>
                        <button type="button" class="btn btn-outline-primary px-4" data-go="plans"><?= t('Change plan') ?></button>
                    </div>
                </div>
                <div class="col-lg-5 order-1 order-lg-2 sb-right d-flex flex-column gap-2">
                    <div class="sb-eyebrow" style="color:#052c65" id="sbKind">&nbsp;</div>
                    <div class="d-flex align-items-baseline gap-2"><span class="sb-days" id="sbDays">—</span><span class="sb-days-lbl" id="sbDaysLbl"></span></div>
                    <div class="sb-bar d-none" id="sbBar"><div style="width:0"></div></div>
                    <div class="small text-muted" id="sbUsed"></div>
                    <div class="mt-1" id="sbKv"></div>
                    <div class="sb-note mt-1 d-none" id="sbRemind"><i class="bi bi-envelope text-primary me-1"></i><?= t('We email you 7, 3 and 1 day before your access ends.') ?></div>
                </div>
            </div>
        </div>

        <div class="small fw-bold text-muted mb-2" style="letter-spacing:1px"><?= mb_strtoupper(t('Needs your attention')) ?></div>
        <div class="row g-3 mb-4">
            <div class="col-12 col-md-4"><button type="button" class="sb-tile" data-go="invoices" id="tileInv"><div class="small text-muted"><?= t('Invoices to pay') ?></div><div class="n">—</div><div class="small text-muted sub"></div></button></div>
            <div class="col-12 col-md-4"><button type="button" class="sb-tile" data-go="contracts" id="tileCon"><div class="small text-muted"><?= t('Contracts to sign') ?></div><div class="n">—</div><div class="small text-muted sub"></div></button></div>
            <div class="col-12 col-md-4"><button type="button" class="sb-tile" data-go="requests" id="tileReq"><div class="small text-muted"><?= t('Requests with BJP') ?></div><div class="n">—</div><div class="small text-muted sub"></div></button></div>
        </div>
    </div>

    <!-- ── Billing details ─────────────────────────────────────────────── -->
    <div id="viewDetails" class="d-none">
        <ul class="nav nav-tabs sb-tabs mb-3" role="tablist">
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabPlans" type="button" data-tab="plans"><?= t('Plans') ?></button></li>
            <li class="nav-item"><button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tabInvoices" type="button" data-tab="invoices"><?= t('Invoices') ?> <span class="badge rounded-pill bl-new d-none" id="newInv">0</span></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabQuotes" type="button" data-tab="quotations"><?= t('Quotations') ?> <span class="badge rounded-pill bl-new d-none" id="newQt">0</span></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabPayments" type="button" data-tab="payments"><?= t('Payments') ?></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabReceipts" type="button" data-tab="receipts"><?= t('Receipts') ?> <span class="badge rounded-pill bl-new d-none" id="newRc">0</span></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabContracts" type="button" data-tab="contracts"><?= t('Contracts') ?> <span class="badge rounded-pill bl-new d-none" id="contractsToSign">0</span></button></li>
            <li class="nav-item"><button class="nav-link" data-bs-toggle="tab" data-bs-target="#tabRequests" type="button" data-tab="requests"><?= t('Requests') ?> <span class="badge rounded-pill bl-new d-none" id="reqWaiting">0</span></button></li>
        </ul>
        <div class="tab-content">
            <div class="tab-pane fade" id="tabPlans">
                <div id="planList">
                    <h5 class="fw-bold mb-1"><?= t('Choose a plan') ?></h5>
                    <div id="plansTabDesc" class="text-muted mb-3"></div>
                    <div id="catalog"><div class="text-muted small"><?= t('Loading...') ?></div></div>
                </div>
                <div id="planPay" class="d-none"></div>
            </div>
            <div class="tab-pane fade show active" id="tabInvoices">
                <div class="alert alert-light border small mb-3"><i class="bi bi-info-circle text-primary me-1"></i><?= t('Invoices come from BJP. Pay by bank or M-Pesa using the details on the invoice; BJP records the payment and your access extends automatically.') ?></div>
                <div class="sb-wrap" data-for="inv">
                    <div class="d-none d-md-block table-responsive"><table id="tblInvoices" class="table table-hover align-middle w-100" data-bms-cards="off">
                        <thead class="table-light"><tr><th><?= t('S/NO') ?></th><th><?= t('Invoice') ?></th><th><?= t('For') ?></th><th><?= t('Date') ?></th><th><?= t('Due') ?></th><th class="text-end"><?= t('Total') ?></th><th class="text-end"><?= t('Balance') ?></th><th><?= t('Status') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
                        <tbody></tbody></table></div>
                    <div class="d-md-none row g-2" id="cardsInvoices"></div>
                </div>
            </div>
            <div class="tab-pane fade" id="tabQuotes">
                <div class="sb-wrap" data-for="qt">
                    <div class="d-none d-md-block table-responsive"><table id="tblQuotes" class="table table-hover align-middle w-100" data-bms-cards="off">
                        <thead class="table-light"><tr><th><?= t('S/NO') ?></th><th><?= t('Quotation') ?></th><th><?= t('For') ?></th><th><?= t('Date') ?></th><th><?= t('Valid until') ?></th><th class="text-end"><?= t('Total') ?></th><th><?= t('Status') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
                        <tbody></tbody></table></div>
                    <div class="d-md-none row g-2" id="cardsQuotes"></div>
                </div>
            </div>
            <div class="tab-pane fade" id="tabPayments">
                <div class="sb-wrap" data-for="pay">
                    <div class="d-none d-md-block table-responsive"><table id="tblPayments" class="table table-hover align-middle w-100" data-bms-cards="off">
                        <thead class="table-light"><tr><th><?= t('S/NO') ?></th><th><?= t('Date') ?></th><th><?= t('Payment') ?></th><th><?= t('Invoice') ?></th><th><?= t('Method') ?></th><th><?= t('Reference') ?></th><th class="text-end"><?= t('Amount (TZS)') ?></th><th class="text-end"><?= t('Proof of payment') ?></th></tr></thead>
                        <tbody></tbody></table></div>
                    <div class="d-md-none row g-2" id="cardsPayments"></div>
                </div>
            </div>
            <div class="tab-pane fade" id="tabReceipts">
                <div class="alert alert-light border small mb-3"><i class="bi bi-info-circle text-primary me-1"></i><?= t('EFD / VFD receipts BJP issued for your paid invoices. Open or download them any time.') ?></div>
                <div class="sb-wrap" data-for="rc">
                    <div class="d-none d-md-block table-responsive"><table id="tblReceipts" class="table table-hover align-middle w-100" data-bms-cards="off">
                        <thead class="table-light"><tr><th><?= t('S/NO') ?></th><th><?= t('Receipt') ?></th><th><?= t('Invoice') ?></th><th><?= t('Receipt date') ?></th><th><?= t('Added') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
                        <tbody></tbody></table></div>
                    <div class="d-md-none row g-2" id="cardsReceipts"></div>
                </div>
            </div>
            <div class="tab-pane fade" id="tabContracts">
                <div class="sb-wrap" data-for="con">
                    <div class="d-none d-md-block table-responsive"><table id="tblContracts" class="table table-hover align-middle w-100" data-bms-cards="off">
                        <thead class="table-light"><tr><th><?= t('S/NO') ?></th><th><?= t('Contract') ?></th><th><?= t('Service') ?></th><th><?= t('Period') ?></th><th><?= t('From') ?></th><th><?= t('To') ?></th><th><?= t('Status') ?></th><th class="text-end"><?= t('Actions') ?></th></tr></thead>
                        <tbody></tbody></table></div>
                    <div class="d-md-none row g-2" id="cardsContracts"></div>
                </div>
            </div>
            <div class="tab-pane fade" id="tabRequests">
                <p class="small text-muted mb-3"><?= t('Requests you sent to BJP. Once BJP prepares the quotation it appears under Quotations.') ?></p>
                <div class="row g-2" id="waitList"></div>
            </div>
        </div>
    </div>
<?php endif; ?>
</div>

<?php if ($tenantId !== null): ?>
<!-- Upgrade contact modal -->
<div class="modal fade" id="upgradeModal" tabindex="-1" aria-labelledby="upgradeModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header" style="background:#0d6efd;color:#fff">
                <h5 class="modal-title" id="upgradeModalLabel"><i class="bi bi-arrow-up-circle me-2"></i><?= t('Request plan change') ?></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 mb-3" id="upgradeCompare"></div>
                <div class="alert alert-info border-0 small mb-0" id="upgradeMsg"></div>
                <?php
                $__e  = $__sup['support_email']     ?? '';
                $__ph = $__sup['support_phone']     ?? '';
                $__wa = $__sup['support_whatsapp']  ?? '';
                $__hrs= $__sup['support_hours']     ?? '';
                if ($__e !== '' || $__ph !== '' || $__wa !== ''):
                ?>
                <hr class="my-3">
                <p class="small fw-semibold mb-2"><?= t('Contact BJP Technologies (T) Ltd') ?></p>
                <div class="d-flex flex-column gap-2">
                    <?php if ($__e !== ''): ?>
                    <a href="mailto:<?= htmlspecialchars($__e, ENT_QUOTES) ?>" class="btn btn-outline-primary btn-sm text-start">
                        <i class="bi bi-envelope me-2"></i><?= htmlspecialchars($__e, ENT_QUOTES) ?>
                    </a>
                    <?php endif; ?>
                    <?php if ($__ph !== ''): ?>
                    <a href="tel:<?= htmlspecialchars($__sup_tel($__ph), ENT_QUOTES) ?>" class="btn btn-outline-primary btn-sm text-start">
                        <i class="bi bi-telephone me-2"></i><?= htmlspecialchars($__ph, ENT_QUOTES) ?>
                    </a>
                    <?php endif; ?>
                    <?php if ($__wa !== ''): ?>
                    <a href="https://wa.me/<?= htmlspecialchars($__sup_tel($__wa), ENT_QUOTES) ?>" target="_blank" rel="noopener" class="btn btn-outline-success btn-sm text-start">
                        <i class="bi bi-whatsapp me-2"></i><?= htmlspecialchars($__wa, ENT_QUOTES) ?> <span class="text-muted"><?= t('(WhatsApp)') ?></span>
                    </a>
                    <?php endif; ?>
                    <?php if ($__hrs !== ''): ?>
                    <div class="small text-muted"><i class="bi bi-clock me-1"></i><?= htmlspecialchars($__hrs, ENT_QUOTES) ?></div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?= t('Close') ?></button>
            </div>
        </div>
    </div>
</div>
<script>
$(function () {
    const API = '<?= buildUrl('api/my_subscription.php') ?>', CSRF = <?= json_encode(csrf_token()) ?>;
    const LANG = <?= json_encode(function_exists('currentLanguage') && currentLanguage() === 'sw' ? 'sw-TZ' : 'en-GB') ?>;
    const L = <?= json_encode([
        'trial' => t('Trial'), 'active' => t('Active'), 'suspended' => t('Suspended'), 'noExpiry' => t('No expiry'),
        'confirmQ' => t('Send this request?'), 'confirmTxt' => t('BJP will review a quotation of %s for %p.'),
        'yes' => t('Yes, send'), 'cancel' => t('Cancel'), 'view' => t('View'), 'error' => t('Error'),
        'notLinked' => t('Your company is not yet linked to a customer account at BJP. You can still send a request — BJP sets up the link when preparing your quotation, then your quotations and invoices appear here.'),
        'unreachable' => t('BJP could not be reached right now. Please try again later.'),
        'paid' => t('Paid'), 'partial' => t('Partly paid'), 'unpaid' => t('Unpaid'), 'approved' => t('Approved'), 'accepted' => t('Accepted'), 'cancelled' => t('Replaced'),
        'waiting' => t('Waiting for BJP'), 'declined' => t('Declined by BJP'), 'new' => t('New'),
        'auto' => t('BJP invoice'), 'manual' => t('Recorded by BJP'), 'months' => t('months'),
        'noServices' => t('BJP has not published subscription periods yet.'),
        'sign' => t('Sign'), 'awaiting_customer' => t('Waiting for your signature'), 'signed' => t('Signed'),
        'awaiting_bjp' => t('Being prepared by BJP'), 'opening' => t('Opening the signing page...'),
        'users' => t('Users'), 'shops' => t('Shops'), 'storage' => t('Storage'), 'modulesLbl' => t('Modules'), 'unlimited' => t('Unlimited'), 'extra' => t('extra'),
        'scheduled' => t('Changes to %n on %d'), 'current' => t('Current'), 'popular' => t('Popular'),
        'period' => t('Period'), 'extras' => t('Extras'), 'perUnit' => t('each'), 'total' => t('Total'),
        'send' => t('Send request'), 'pickPeriod' => t('Choose a period first.'), 'noPlan' => t('No plan yet'),
        'modules' => t('%d modules'), 'alsoIncluded' => t('Also included'),
        'kTrial' => t('Free trial'), 'kPaid' => t('Paid subscription'), 'kGrace' => t('Access ended'), 'kNoEnd' => t('No end date'),
        'daysLeft' => t('days left'), 'dayLeft' => t('day left'), 'daysToRenew' => t('days to renew'),
        'used' => t('%u of %t days used'), 'started' => t('Period started'), 'trialStarted' => t('Trial started'),
        'until' => t('Access until'), 'trialEnds' => t('Trial ends'), 'lastPay' => t('Last payment'), 'graceUntil' => t('Data kept until'),
        'noEndTxt' => t('Your plan was set up by BJP without an end date.'),
        'stTrial' => t('Free trial'), 'stActive' => t('Active'), 'stSoon' => t('Ends soon'), 'stOver' => t('Access ended'),
        'bTrial' => t('Your free trial ends in %d days, on %e.'), 'bTrial1' => t('Your free trial ends tomorrow, %e.'), 'bTrial0' => t('Your free trial ends today.'),
        'bPaid' => t('Your plan ends in %d days, on %e.'), 'bPaid1' => t('Your plan ends tomorrow, %e.'), 'bPaid0' => t('Your plan ends today.'),
        'bOver' => t('Your access ended on %e. Renew by %g to keep using the system.'),
        'choosePlan' => t('Choose a plan'), 'renewNow' => t('Renew now'), 'renewX' => t('Renew %n'), 'renew' => t('Renew'),
        'allPaid' => t('All paid'), 'toPay' => t('%s TZS to pay'), 'nothingSign' => t('Nothing to sign'), 'signNow' => t('Open to sign'),
        'noReq' => t('No open requests'), 'sinceX' => t('%n · waiting since %d'),
        'eInv' => t('No invoices yet.'), 'eQt' => t('No quotations yet.'), 'ePay' => t('No payments recorded yet.'), 'eRc' => t('No receipts yet.'), 'invoiceLbl' => t('Invoice'), 'eCon' => t('No contracts yet.'), 'eReq' => t('No requests yet. Choose a plan under Plans to send one.'),
        'subscription' => t('Subscription'), 'billing' => t('Billing details'), 'balance' => t('Balance'),
        'plansTrialDesc' => t('Your free trial ends on %e.'),
        'plansPickDesc' => t('Choose a plan first, then choose the period to pay for.'),
        'plansPaidDesc'  => t('Your current plan is shown below. To upgrade or change your plan, contact BJP Technologies (T) Ltd — they will prepare a quotation and your new plan applies when you pay.'),
        'yourCurrentPlan' => t('Your current plan'), 'requestUpgrade' => t('Request plan change'),
        'contactBJP' => t('Contact BJP Technologies (T) Ltd to change your plan.'),
        'requestedPlan' => t('Requested plan'), 'or' => t('or'),
        'upgradeNote' => t('You are on a paid plan. To upgrade or switch plans, contact BJP — they will prepare a quotation. An upgrade applies immediately when you pay; a smaller plan applies when your current period ends.'),
        'sendRequest' => t('Send request'),
        'tsUsage' => t('You use %u users and %s shops now.'),
        'tsCurrent' => t('Your plan'),
        'tsConfirmQ' => t('Switch to %n?'),
        'tsConfirmTxt' => t('Your limits become: %l. The change applies right away. Your free trial still ends on %e.'),
        'tsYes' => t('Yes, switch'), 'tsDone' => t('Plan changed'),
        'pickPlan' => t('Choose this plan'), 'payPlan' => t('Pay for this plan'), 'backPlans' => t('Back to plans'),
        'payPeriod' => t('Choose a payment period'), 'plan' => t('Plan'), 'perMonth' => t('per month'), 'savePct' => t('Save %s%'),
        'users1' => t('%d user'), 'usersN' => t('%d users'), 'usersAll' => t('Unlimited users'),
        'shops1' => t('%d shop'), 'shopsN' => t('%d shops'), 'shopsAll' => t('Unlimited shops'),
        'month1' => t('%d month'), 'monthN' => t('%d months'), 'year1' => t('%d year'), 'yearN' => t('%d years'),
        'moreItems' => t('Show %d more'),
        'sendNote' => t('BJP reviews your request and sends a quotation. You pay nothing now.'),
        'useFree' => t('Use free until %e'),
        'useFreeNote' => t('The plan changes right away. Your trial end date stays the same.'),
    ]) ?>;
    // Module names in the reader's language (the plan lists carry the registry's English labels).
    const MODS = <?= json_encode((function () {
        $m = [];
        foreach (bmsFeatureRegistry() as $f) $m[(string)$f['label']] = t((string)$f['label']);
        return (object)$m;
    })()) ?>;
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = n => Number(n || 0).toLocaleString(undefined, { minimumFractionDigits: 0, maximumFractionDigits: 2 });
    const dmy = s => s ? String(s).slice(0, 10).split('-').reverse().join('/') : '—';
    const longDate = s => { if (!s) return '—'; const d = new Date(String(s).slice(0, 10) + 'T00:00:00'); return isNaN(d) ? dmy(s) : d.toLocaleDateString(LANG, { day: 'numeric', month: 'short', year: 'numeric' }); };
    const pill = (txt, bg, fg) => `<span class="badge" style="background:${bg};color:${fg}">${esc(txt)}</span>`;
    const badge = st => {
        const map = { paid: ['#052c65', '#fff'], approved: ['#0d6efd', '#fff'], accepted: ['#052c65', '#fff'], partial: ['#cfe2ff', '#084298'],
                      unpaid: ['#e9ecef', '#495057'], cancelled: ['#6c757d', '#fff'], waiting: ['#bfdbfe', '#1e3a8a'], declined: ['#6c757d', '#fff'] };
        const [bg, fg] = map[st] || ['#e9ecef', '#495057'];
        return pill(L[st] || st, bg, fg);
    };
    const newChip = d => d.is_new ? ` <span class="badge rounded-pill bl-new">${L.new}</span>` : '';
    const lines = d => (d.lines || []).map(l => esc(l.name) + (Number(l.qty) !== 1 ? ` × ${Number(l.qty)}` : '') + (l.term ? ` <span class="text-primary">(${esc(l.term)})</span>` : '')).join('<br>');
    const gear = url => url ? `<div class="dropdown d-flex justify-content-end"><button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown"><i class="bi bi-gear-fill me-1"></i></button>
        <ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2"><li><a class="dropdown-item py-2 rounded" href="${esc(url)}" target="_blank" rel="noopener"><i class="bi bi-eye text-primary me-2"></i>${L.view}</a></li></ul></div>` : '';
    // An empty list shows one short line instead of an empty table with paging.
    const dt = (id, cols, right) => $(id).DataTable({ responsive: false, scrollX: false, autoWidth: false, pageLength: 25, order: [], dom: 'rtip',
        columnDefs: [$.extend({ targets: 0 }, BMSSerial.column()), { targets: cols, orderable: false }, { targets: right, className: 'text-end' }] });
    const tInv = dt('#tblInvoices', [8], [5, 6, 8]), tQt = dt('#tblQuotes', [7], [5, 7]), tPay = dt('#tblPayments', [7], [6, 7]), tRc = dt('#tblReceipts', [5], [5]), tCon = dt('#tblContracts', [7], [7]);
    const fill = (key, table, rows, emptyTxt) => {
        const wrap = $(`.sb-wrap[data-for="${key}"]`);
        wrap.find('.sb-empty').remove();
        table.clear().rows.add(rows).draw();
        wrap.children('div').toggleClass('sb-hide', !rows.length);
        if (!rows.length) wrap.append(`<div class="sb-empty">${esc(emptyTxt)}</div>`);
        else table.columns.adjust();
    };
    const cards = (sel, list, fn) => $(sel).html(list.map(fn).join(''));
    const cardBtn = url => url ? `<div class="card-footer bg-white border-top p-0"><div style="display:flex;gap:4px;padding:6px;"><a class="btn btn-sm btn-outline-primary" style="flex:1;padding:3px 4px" href="${esc(url)}" target="_blank" rel="noopener"><i class="bi bi-eye"></i></a></div></div>` : '';
    const items = list => (list || []).map(i => `<div class="d-flex justify-content-between py-1"><span><i class="bi bi-check2 text-primary me-1"></i>${esc(i.label)}</span>${i.value ? `<span class="text-muted">${esc(i.value)}</span>` : ''}</div>`).join('');
    const storage = mb => mb === null || mb === undefined ? L.unlimited : (mb >= 1024 ? (Math.round(mb / 102.4) / 10) + ' GB' : mb + ' MB');
    let curPlanKey = null, curPlanName = '', periodKind = null;

    // ── Views ──────────────────────────────────────────────────────────
    function showView(details, tab) {
        $('#viewPlan').toggleClass('d-none', details);
        $('#viewDetails').toggleClass('d-none', !details);
        $('#toDetails').toggleClass('d-none', details);
        $('#toPlan').toggleClass('d-none', !details);
        $('#pageTitle').text(details ? L.billing : L.subscription);
        if (details && tab) bootstrap.Tab.getOrCreateInstance($(`.sb-tabs [data-tab="${tab}"]`)[0]).show();
        if (details) setTimeout(() => [tInv, tQt, tPay, tRc, tCon].forEach(t => t.columns.adjust()), 200);
        history.replaceState(null, '', details ? '#billing' + (tab ? '-' + tab : '') : location.pathname + location.search);
        window.scrollTo(0, 0);
    }
    $('#toDetails').on('click', () => showView(true, null));
    $('#toPlan').on('click', () => showView(false));
    $(document).on('click', '[data-go]', function () { showView(true, $(this).data('go')); });
    $('.sb-tabs [data-tab]').on('shown.bs.tab', function () {
        history.replaceState(null, '', '#billing-' + $(this).data('tab'));
        [tInv, tQt, tPay, tRc, tCon].forEach(t => t.columns.adjust());
    });
    const hm = location.hash.match(/^#billing(?:-(\w+))?$/);
    if (hm) showView(true, hm[1] || null);

    // ── My plan ────────────────────────────────────────────────────────
    function renderPlan(r) {
        const st = r.tenant.status, per = r.period || { kind: 'no_end' }, d = r.days_left, p = r.plan;
        curPlanKey = p ? p.plan_key : null;
        curPlanName = p && p.name ? p.name : '';
        periodKind = per.kind;
        // Line under "Choose a plan" (on a trial, loadPlans adds the users and shops in use).
        $('#plansTabDesc').text(per.kind === 'paid' ? L.plansPaidDesc : per.kind === 'trial' && r.ends_at ? L.plansTrialDesc.replace('%e', longDate(r.ends_at)) : L.plansPickDesc);
        $('#sbProduct').text(p && p.product ? p.product : ' ');
        $('#sbName').text(curPlanName || L.noPlan);
        $('#sbDesc').text(p ? (p.tagline || p.description || '') : '').toggleClass('d-none', !(p && (p.tagline || p.description)));
        // Status pill: blue scale only; red once access has ended.
        const soon = d !== null && d >= 0 && d <= 7;
        const [stTxt, bg, fg] = per.kind === 'grace' ? [L.stOver, '#dc3545', '#fff'] : st === 'trial' ? [L.stTrial, '#cfe2ff', '#084298'] : soon ? [L.stSoon, '#bfdbfe', '#1e3a8a'] : [L.stActive, '#0d6efd', '#fff'];
        $('#sbStatus').text(stTxt).css({ background: bg, color: fg });
        $('#sbRenew').html(`<i class="bi bi-arrow-repeat me-1"></i>${esc(st === 'trial' ? L.choosePlan : (curPlanName ? L.renewX.replace('%n', curPlanName) : L.renew))}`);
        if (p) {
            const lim = (val, extra, lbl) => `<div class="col-6 col-sm-3 sb-limit"><b>${val}${extra > 0 ? ` <small class="text-primary fs-6">+${extra}</small>` : ''}</b><span>${esc(lbl)}</span></div>`;
            $('#sbLimits').html(lim(p.max_users === null ? L.unlimited : p.max_users, p.extra_users, L.users) + lim(p.max_shops === null ? L.unlimited : p.max_shops, p.extra_shops, L.shops)
                + lim(storage(p.max_storage_mb), 0, L.storage) + lim((p.modules || []).length, 0, L.modulesLbl)).removeClass('d-none');
            $('#sbModules').text((p.modules || []).length ? L.modulesLbl + ': ' + p.modules.join(' · ') : '').toggleClass('d-none', !(p.modules || []).length);
            $('#sbItems').html((p.items || []).length ? `<div class="fw-semibold mb-1">${esc(L.alsoIncluded)}</div>${items(p.items)}` : '').toggleClass('d-none', !(p.items || []).length);
            $('#sbScheduled').html(p.scheduled ? `<i class="bi bi-calendar-event text-primary me-1"></i>${esc(L.scheduled.replace('%n', p.scheduled.name).replace('%d', longDate(p.scheduled.at)))}` : '').toggleClass('d-none', !p.scheduled);
        } else {
            $('#sbLimits').addClass('d-none');
        }
        // Right panel: the running period.
        const kindTxt = { trial: L.kTrial, paid: L.kPaid, grace: L.kGrace, no_end: L.kNoEnd }[per.kind] || '';
        $('#sbKind').text(kindTxt);
        if (per.kind === 'no_end') {
            $('#sbDays').text('∞'); $('#sbDaysLbl').text(''); $('#sbUsed').text(L.noEndTxt);
        } else if (per.kind === 'grace') {
            const g = per.grace_until ? Math.max(0, Math.round((new Date(per.grace_until + 'T00:00:00') - new Date(new Date().toDateString())) / 86400000)) : 0;
            $('#sbDays').text(g); $('#sbDaysLbl').text(L.daysToRenew); $('#sbUsed').text('');
        } else {
            $('#sbDays').text(d); $('#sbDaysLbl').text(d === 1 ? L.dayLeft : L.daysLeft);
            $('#sbUsed').text(per.total_days ? L.used.replace('%u', per.used_days).replace('%t', per.total_days) : '');
        }
        const pct = per.total_days ? Math.min(100, Math.round(per.used_days * 100 / per.total_days)) : null;
        $('#sbBar').toggleClass('d-none', pct === null || per.kind === 'grace').find('div').css('width', (pct || 0) + '%');
        const kv = (k, v) => `<div class="sb-kv"><span>${esc(k)}</span><b>${esc(v)}</b></div>`;
        const lastPay = (r.payments || [])[0];
        let rows = '';
        if (per.starts_at) rows += kv(st === 'trial' ? L.trialStarted : L.started, longDate(per.starts_at));
        if (r.ends_at) rows += kv(st === 'trial' ? L.trialEnds : L.until, longDate(r.ends_at));
        if (per.kind === 'grace' && per.grace_until) rows += kv(L.graceUntil, longDate(per.grace_until));
        if (lastPay) rows += kv(L.lastPay, money(lastPay.amount_tzs) + ' TZS · ' + lastPay.duration_months + ' ' + L.months);
        $('#sbKv').html(rows);
        $('#sbRemind').toggleClass('d-none', per.kind === 'no_end' || per.kind === 'grace');
        // Banner: the last 7 days, and after the end date.
        let banner = '', over = false;
        if (per.kind === 'grace') { banner = L.bOver.replace('%e', longDate(r.ends_at)).replace('%g', longDate(per.grace_until)); over = true; }
        else if (soon) {
            const k = st === 'trial' ? 'bTrial' : 'bPaid';
            banner = (d === 0 ? L[k + '0'] : d === 1 ? L[k + '1'] : L[k].replace('%d', d)).replace('%e', longDate(r.ends_at));
        }
        $('#sbBanner').toggleClass('d-none', !banner).toggleClass('over', over).toggleClass('soon', !over);
        $('#sbBannerText').text(banner);
        $('#sbBannerBtn').text(st === 'trial' ? L.choosePlan : L.renewNow);
    }
    function tile(id, n, sub, hot) {
        $(id).toggleClass('hot', hot).find('.n').text(n);
        $(id).find('.sub').text(sub);
    }

    function loadStatus() {
        return $.getJSON(API, { action: 'status' }).done(r => {
            if (!r.success) return;
            renderPlan(r);
        });
    }

    // ── Plans: step 1 choose a plan, step 2 choose the period and send ──
    // One entry per plan. `terms` (BJP's catalogue) are the periods to pay for; `free` = the
    // company may move to it itself during the free trial (Superadmin's list). A plan can have both.
    let services = [], trialPlans = [], trialEnds = null, catalogMsg = '', entries = [], sel = null;   // sel = the open plan: { id, term }
    function buildEntries() {
        entries = [];
        const free = new Map(trialPlans.map(p => [String(p.plan_key), p]));
        const add = e => { e.cur = e.key !== null && e.key === curPlanKey; e.free = e.key !== null && !e.cur && free.has(e.key); e.id = entries.length; entries.push(e); };
        services.forEach(s => {
            if (!(s.plans || []).length) {
                add({ svc: s, group: s.name, key: null, name: s.name, users: undefined, shops: undefined, modules: [], items: [], terms: s.terms });
                return;
            }
            s.plans.forEach(p => {
                const terms = s.terms.filter(t => t.plan_key === p.plan_key);
                if (!terms.length && !free.has(String(p.plan_key)) && p.plan_key !== curPlanKey) return;
                add({ svc: s, group: s.name, key: String(p.plan_key), name: p.name, popular: p.is_popular, users: p.max_users, shops: p.max_shops,
                      modules: p.modules || [], items: p.items || [], terms });
            });
        });
        const have = new Set(entries.map(e => e.key));
        trialPlans.filter(p => !have.has(String(p.plan_key))).forEach(p => add({ svc: null, group: p.product_name || '', key: String(p.plan_key), name: p.name,
            popular: p.is_popular, users: p.max_users, shops: p.max_shops, modules: p.modules || [], items: [], terms: [], price: p.price }));
    }
    const count = (n, one, many, all) => n === null ? all : (Number(n) === 1 ? one : many).replace('%d', n);
    const usersTxt = n => count(n, L.users1, L.usersN, L.usersAll), shopsTxt = n => count(n, L.shops1, L.shopsN, L.shopsAll);
    // "Basic — 3 months" → "3 months", in the reader's language; any other label is shown as BJP wrote it.
    const periodTxt = label => {
        const txt = String(label || '').replace(/^.*?—\s*/, ''), m = txt.match(/^(\d+)\s*(month|year)s?$/i);
        return m ? count(m[1], L[m[2].toLowerCase() + '1'], L[m[2].toLowerCase() + 'N'], '') : txt;
    };
    const monthTerm = e => e.terms.find(t => Number(t.months) === 1);
    function cardPrice(e) {
        const t = monthTerm(e) || e.terms.find(x => x.is_default) || e.terms[0];
        const p = t ? { price: t.price, label: t.term_label, months: t.months } : e.price ? { price: e.price.price_tzs, label: e.price.term_label, months: e.price.months } : null;
        return p ? `<div class="pl-price"><b>${money(p.price)}</b><span>TZS ${Number(p.months) === 1 ? esc(L.perMonth) : '/ ' + esc(periodTxt(p.label))}</span></div>` : '';
    }
    // Paying is offered only when BJP sells a period; the free move only during the trial.
    const canOpen = e => e.terms.length > 0 || e.free;
    function planCard(e) {
        const li = x => `<li><i class="bi bi-check2"></i><span>${x}</span></li>`;
        const rows = [];
        if (e.users !== undefined) rows.push(li(esc(usersTxt(e.users))));
        if (e.shops !== undefined) rows.push(li(esc(shopsTxt(e.shops))));
        e.items.forEach(i => rows.push(li(esc(i.label) + (i.value ? ` <span class="text-muted">${esc(i.value)}</span>` : ''))));
        e.modules.forEach(m => rows.push(li(esc(MODS[m] || m))));
        const top = rows.length > 7 ? 6 : rows.length, rest = rows.slice(top);
        const label = e.cur ? (periodKind === 'trial' ? L.payPlan : L.renew) : L.pickPlan;
        return `<div class="pl-card ${e.cur ? 'cur' : ''}">
            <div class="pl-head"><h6 class="pl-name">${esc(e.name)}</h6>${e.cur ? `<span class="pl-chip cur">${esc(L.tsCurrent)}</span>` : e.popular ? `<span class="pl-chip">${esc(L.popular)}</span>` : ''}</div>
            ${cardPrice(e)}
            <button type="button" class="btn btn-primary w-100 pl-btn pl-pick" data-id="${e.id}" ${canOpen(e) ? '' : 'disabled'}>${esc(canOpen(e) ? label : L.tsCurrent)}</button>
            ${rows.length ? `<ul class="pl-list">${rows.slice(0, top).join('')}</ul>` : ''}
            ${rest.length ? `<details class="pl-more"><summary>${esc(L.moreItems.replace('%d', rest.length))}</summary><ul class="pl-list">${rest.join('')}</ul></details>` : ''}</div>`;
    }
    function renderPlans() {
        const groups = [...new Set(entries.map(e => e.group))];
        $('#catalog').html(!entries.length ? `<div class="sb-empty">${esc(catalogMsg || L.noServices)}</div>` : groups.map(g => `<div class="mb-4">
            ${groups.length > 1 && g ? `<div class="fw-bold mb-2">${esc(g)}</div>` : ''}<div class="pl-grid">${entries.filter(e => e.group === g).map(planCard).join('')}</div></div>`).join(''));
    }
    function openPlan(id) {
        const e = entries[id];
        if (!e || !canOpen(e)) return;
        sel = { id, term: e.terms.length ? String((e.terms.find(t => t.is_default) || e.terms[0]).term_id) : null };
        renderPay();
        $('#planList').addClass('d-none'); $('#planPay').removeClass('d-none');
        window.scrollTo(0, 0);
        $('#payTitle').trigger('focus');
    }
    function closePlan() {
        sel = null;
        $('#planPay').addClass('d-none').html(''); $('#planList').removeClass('d-none');
        window.scrollTo(0, 0);
    }
    const curTerm = e => e.terms.find(t => String(t.term_id) === sel.term);
    function renderPay() {
        const e = entries[sel.id], term = curTerm(e), m1 = monthTerm(e);
        const extras = term ? ((e.svc && e.svc.extras) || []).filter(x => x.plan_price_id === term.plan_price_id && term.plan_price_id !== undefined) : [];
        // What a longer period saves against paying month by month.
        const saving = t => m1 && Number(m1.price) > 0 && Number(t.months) > 1 ? Math.round(100 - Number(t.price) * 100 / (Number(m1.price) * Number(t.months))) : 0;
        // A paid company moving to another plan contacts BJP; everyone else sends the request.
        const change = periodKind === 'paid' && e.key && e.key !== curPlanKey;
        const [icon, label] = change ? ['arrow-up-circle', L.requestUpgrade] : periodKind === 'paid' && e.cur ? ['arrow-repeat', L.renew] : ['send', L.sendRequest];
        $('#planPay').html(`
            <button type="button" class="btn btn-link p-0 mb-3 text-decoration-none fw-semibold" id="payBack" style="min-height:44px"><i class="bi bi-arrow-left me-1"></i>${esc(L.backPlans)}</button>
            <div class="pl-pay"><div>
                <h5 class="fw-bold mb-3" id="payTitle" tabindex="-1" style="outline:0">${esc(L.payPeriod)}</h5>
                ${e.terms.length ? `<div class="pl-terms">${e.terms.map(t => `<button type="button" class="pl-term ${String(t.term_id) === sel.term ? 'sel' : ''}" data-term="${esc(String(t.term_id))}" aria-pressed="${String(t.term_id) === sel.term}">
                    <span class="ring"></span><span><span class="fw-semibold">${esc(periodTxt(t.term_label))}</span>${saving(t) > 0 ? ` <span class="pl-save">${esc(L.savePct.replace('%s', saving(t)))}</span>` : ''}<br>${money(t.price)} TZS</span></button>`).join('')}</div>`
                    : `<div class="sb-empty">${esc(catalogMsg || L.noServices)}</div>`}
                ${extras.length ? `<div class="fw-bold mt-4 mb-2">${esc(L.extras)}</div>${extras.map(x => `<div class="d-flex align-items-center gap-2 mb-2">
                    <input type="number" min="0" max="99" step="1" value="0" class="form-control bl-extra" style="width:84px" aria-label="${esc(x.name)}" data-tok="${esc(x.term_id)}" data-price="${esc(x.price)}">
                    <span>${esc(x.name)} <span class="text-muted">— ${money(x.price)} TZS ${esc(L.perUnit)}</span></span></div>`).join('')}` : ''}
            </div><div class="pl-sum">
                <h5 class="fw-bold mb-0">${esc(e.name)}</h5>
                ${e.users !== undefined ? `<div class="kv"><span>${esc(L.plan)}</span><b>${esc(usersTxt(e.users))} · ${esc(shopsTxt(e.shops))}</b></div>` : ''}
                ${term ? `<div class="kv"><span>${esc(L.period)}</span><b>${esc(periodTxt(term.term_label))}</b></div>
                <div class="kv" id="payExtras" style="display:none"><span>${esc(L.extras)}</span><b></b></div>
                <div class="kv tot"><span>${esc(L.total)}</span><b id="payTotal"></b></div>
                <button type="button" class="btn btn-primary w-100 pl-btn" id="paySend"><i class="bi bi-${icon} me-1"></i>${esc(label)}</button>
                ${change ? '' : `<div class="pl-hint">${esc(L.sendNote)}</div>`}` : ''}
                ${e.free ? `<button type="button" class="btn ${term ? 'btn-outline-primary' : 'btn-primary'} w-100 pl-btn" id="payFree">${esc(L.useFree.replace('%e', longDate(trialEnds)))}</button>
                <div class="pl-hint">${esc(L.useFreeNote)}</div>` : ''}
            </div></div>`);
        recalc();
    }
    function recalc() {
        const t = curTerm(entries[sel.id]);
        if (!t) return;
        let ex = 0;
        $('.bl-extra').each(function () { ex += Math.max(0, parseInt(this.value, 10) || 0) * Number($(this).data('price')); });
        $('#payExtras').toggle(ex > 0).find('b').text(money(ex) + ' TZS');
        $('#payTotal').text(money(Number(t.price) + ex) + ' TZS');
    }
    /** Both lists, then one set of cards: either may be missing (no BJP link yet, or not on a trial). */
    function loadPlans() {
        const load = action => $.getJSON(API, { action }).then(r => r, x => $.Deferred().resolve({ success: false, message: (x.responseJSON || {}).message || L.unreachable }));
        return $.when(load('catalog'), periodKind === 'trial' ? load('trial_plans') : { success: false }).done((c, tr) => {
            services = c.success ? (c.services || []) : [];
            catalogMsg = c.success ? '' : (c.message || L.unreachable);
            const trial = !!(tr.success && tr.available);
            trialPlans = trial ? (tr.plans || []) : [];
            trialEnds = trial ? tr.trial_ends_at : null;
            if (trial) {
                const u = tr.usage || {};
                $('#plansTabDesc').text(L.plansTrialDesc.replace('%e', longDate(trialEnds)) + ' ' + L.tsUsage.replace('%u', u.users ?? 0).replace('%s', u.shops ?? 0));
            }
            buildEntries();
            renderPlans();
        });
    }
    $(document).on('click', '.pl-pick', function () { openPlan(Number($(this).data('id'))); });
    $(document).on('click', '#payBack', closePlan);
    $(document).on('click', '.pl-term', function () {
        sel.term = String($(this).data('term'));
        renderPay();
        $('.pl-term.sel').trigger('focus');
    });
    $(document).on('input change', '.bl-extra', function () {
        const v = parseInt(this.value, 10);
        if (isNaN(v) || v < 0) this.value = 0; else if (v > 99) this.value = 99; else if (String(v) !== this.value) this.value = v;
        recalc();
    });
    function sendRequest(b, e, t) {
        const extras = {};
        $('.bl-extra').each(function () { const q = parseInt(this.value, 10) || 0; if (q > 0) extras[$(this).data('tok')] = q; });
        Swal.fire({ title: L.confirmQ, text: L.confirmTxt.replace('%s', $('#payTotal').text()).replace('%p', e.name + ' — ' + periodTxt(t.term_label)),
            icon: 'question', showCancelButton: true, confirmButtonText: L.yes, cancelButtonText: L.cancel, confirmButtonColor: '#0d6efd' })
        .then(x => {
            if (!x.isConfirmed) return;
            const orig = b.html();
            b.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');
            $.ajax({ url: API, type: 'POST', dataType: 'json', data: { action: 'request', _csrf: CSRF, product_id: e.svc.product_id, term_id: t.term_id, extras: JSON.stringify(extras) } })
                .done(r => {
                    if (r.success) {
                        loadDocs();
                        closePlan();
                        Swal.fire({ icon: 'success', title: r.request_number || r.quotation_number, text: r.message, confirmButtonColor: '#0d6efd' });
                    } else Swal.fire({ icon: 'error', title: L.error, text: r.message });
                })
                .fail(x => Swal.fire({ icon: 'error', title: L.error, text: (x.responseJSON || {}).message || L.unreachable }))
                .always(() => b.prop('disabled', false).html(orig));
        });
    }
    function showUpgradeModal(s, targetPlanKey) {
        const curPlan = s.plans.find(p => p.plan_key === curPlanKey);
        const tPlan   = s.plans.find(p => p.plan_key === targetPlanKey);
        const fmtU = u => u === null ? L.unlimited : String(u) + ' ' + L.users;
        const fmtS = sh => sh === null ? L.unlimited : String(sh) + ' ' + L.shops;
        const col = (p, lbl) => p ? `<div class="col-6"><div class="border rounded p-2 h-100"><div class="small fw-bold text-muted mb-1">${esc(lbl)}</div>
            <div class="fw-bold">${esc(p.name)}</div>
            <div class="small text-muted">${esc(fmtU(p.max_users === undefined ? null : p.max_users))} · ${esc(fmtS(p.max_shops === undefined ? null : p.max_shops))}</div>
            ${p.tagline ? `<div class="small text-primary">${esc(p.tagline)}</div>` : ''}</div></div>` : '';
        const curCol = col(curPlan, L.yourCurrentPlan);
        const tCol   = col(tPlan,   L.requestedPlan);
        $('#upgradeCompare').html(curCol + tCol);
        $('#upgradeMsg').text(L.upgradeNote);
        new bootstrap.Modal(document.getElementById('upgradeModal')).show();
    }
    $(document).on('click', '#paySend', function () {
        const e = entries[sel.id], t = curTerm(e);
        if (!t) { Swal.fire({ icon: 'info', title: L.pickPeriod, confirmButtonColor: '#0d6efd' }); return; }
        // Paid company choosing a DIFFERENT plan → show contact modal instead of sending
        if (periodKind === 'paid' && e.key && e.key !== curPlanKey) { showUpgradeModal(e.svc, e.key); return; }
        sendRequest($(this), e, t);
    });

    // ── Free trial: switch plan yourself ───────────────────────────────
    $(document).on('click', '#payFree', function () {
        const b = $(this), p = entries[sel.id], ends = longDate(trialEnds);
        Swal.fire({ title: L.tsConfirmQ.replace('%n', p.name), text: L.tsConfirmTxt.replace('%l', usersTxt(p.users) + ' · ' + shopsTxt(p.shops)).replace('%e', ends),
            icon: 'question', showCancelButton: true, confirmButtonText: L.tsYes, cancelButtonText: L.cancel, confirmButtonColor: '#0d6efd' })
        .then(x => {
            if (!x.isConfirmed) return;
            const orig = b.html();
            b.prop('disabled', true).html('<span class="spinner-border spinner-border-sm"></span>');
            $.ajax({ url: API, type: 'POST', dataType: 'json', data: { action: 'trial_switch', _csrf: CSRF, plan_key: p.key } })
                .done(r => {
                    if (r.success) {
                        // Menus and limits follow the new plan on the next page load.
                        Swal.fire({ icon: 'success', title: L.tsDone, text: r.message, confirmButtonColor: '#0d6efd' }).then(() => location.reload());
                    } else Swal.fire({ icon: 'error', title: L.error, text: r.message });
                })
                .fail(x => Swal.fire({ icon: 'error', title: L.error, text: (x.responseJSON || {}).message || L.unreachable }))
                .always(() => b.prop('disabled', false).html(orig));
        });
    });

    // ── Documents ──────────────────────────────────────────────────────
    function loadDocs() {
        $.getJSON(API, { action: 'documents' }).done(r => {
            if (!r.success) return;
            $('#notLinked').remove();
            if (r.linked === false) $('#tabInvoices').prepend(`<div class="alert alert-light border small" id="notLinked">${L.notLinked}</div>`);
            const inv = r.invoices || [], qt = r.quotations || [], wait = r.requests || [];
            $('#waitList').html(wait.length ? wait.map(w => `<div class="col-12 col-md-6"><div class="border rounded-3 p-3 h-100 bg-white">
                <div class="d-flex justify-content-between"><span class="fw-bold">${esc(w.number)}</span>${badge(w.status === 'declined' ? 'declined' : 'waiting')}</div>
                <div class="small">${dmy(w.date)} · ${money(w.total)} TZS</div><div class="bl-lines">${lines(w)}</div>
                ${w.status === 'declined' && w.reason ? `<div class="small text-muted mt-1"><i class="bi bi-info-circle me-1"></i>${esc(w.reason)}</div>` : ''}</div></div>`).join('')
                : `<div class="col-12"><div class="sb-empty">${L.eReq}</div></div>`);
            const waiting = wait.filter(w => w.status !== 'declined');
            $('#reqWaiting').text(waiting.length).toggleClass('d-none', !waiting.length);
            tile('#tileReq', waiting.length, waiting.length ? L.sinceX.replace('%n', waiting[0].number).replace('%d', longDate(waiting[0].date)) : L.noReq, waiting.length > 0);
            const owing = inv.filter(d => d.status === 'unpaid' || d.status === 'partial');
            const due = owing.reduce((a, d) => a + Number(d.balance || 0), 0);
            tile('#tileInv', owing.length, owing.length ? L.toPay.replace('%s', money(due)) : L.allPaid, owing.length > 0);
            const nInv = inv.filter(d => d.is_new).length, nQt = qt.filter(d => d.is_new).length;
            $('#newInv').text(nInv).toggleClass('d-none', !nInv); $('#newQt').text(nQt).toggleClass('d-none', !nQt);
            $('.bms-billing-badge').addClass('d-none');
            fill('inv', tInv, inv.map((d, i) => [i + 1, esc(d.number) + newChip(d), `<div class="bl-lines">${lines(d)}</div>`, dmy(d.date), dmy(d.due_date), money(d.total), money(d.balance), badge(d.status), gear(d.view_url)]), L.eInv);
            fill('qt', tQt, qt.map((d, i) => [i + 1, esc(d.number) + newChip(d), `<div class="bl-lines">${lines(d)}</div>`, dmy(d.date), dmy(d.valid_until), money(d.total), badge(d.status), gear(d.view_url)]), L.eQt);
            cards('#cardsInvoices', inv, d => `<div class="col-12"><div class="card border-0 shadow-sm"><div class="card-body p-3">
                <div class="d-flex justify-content-between"><span class="fw-bold">${esc(d.number)}${newChip(d)}</span>${badge(d.status)}</div>
                <div class="bl-lines">${lines(d)}</div>
                <div class="small">${dmy(d.date)} · ${money(d.total)} TZS</div><div class="small text-muted">${esc(L.balance)} ${money(d.balance)}</div></div>${cardBtn(d.view_url)}</div></div>`);
            cards('#cardsQuotes', qt, d => `<div class="col-12"><div class="card border-0 shadow-sm"><div class="card-body p-3">
                <div class="d-flex justify-content-between"><span class="fw-bold">${esc(d.number)}${newChip(d)}</span>${badge(d.status)}</div>
                <div class="bl-lines">${lines(d)}</div>
                <div class="small">${dmy(d.date)} · ${money(d.total)} TZS</div></div>${cardBtn(d.view_url)}</div></div>`);

            // Payments BJP recorded on your invoices, with the proof of payment it attached.
            const pays = r.payments || [], rcs = r.receipts || [];
            const method = m => m ? String(m).replace(/_/g, ' ').replace(/^./, c => c.toUpperCase()) : '—';
            const invLink = (num, url) => url ? `<a href="${esc(url)}" target="_blank" rel="noopener">${esc(num)}</a>` : esc(num);
            const proofs = p => (p.proofs || []).length ? (p.proofs || []).map(f => `<a class="btn btn-sm btn-outline-primary ms-1" href="${esc(f.url)}" target="_blank" rel="noopener" title="${esc(f.name)}"><i class="bi bi-paperclip"></i></a>`).join('') : `<span class="text-muted small">—</span>`;
            fill('pay', tPay, pays.map((p, i) => [i + 1, dmy(p.date), esc(p.number || '—'), invLink(p.invoice_number, p.invoice_url), esc(method(p.method)), esc(p.reference || '—'), money(p.amount), proofs(p)]), L.ePay);
            cards('#cardsPayments', pays, p => `<div class="col-12"><div class="card border-0 shadow-sm"><div class="card-body p-3">
                <div class="d-flex justify-content-between"><span class="fw-bold">${money(p.amount)} TZS</span><small class="text-muted">${dmy(p.date)}</small></div>
                <div class="small">${esc(p.number || '')} · ${invLink(p.invoice_number, p.invoice_url)}</div>
                <div class="small text-muted">${esc(method(p.method))}${p.reference ? ' · ' + esc(p.reference) : ''}</div>
                ${(p.proofs || []).length ? `<div class="mt-2">${proofs(p)}</div>` : ''}</div></div></div>`);

            // EFD / VFD receipts.
            const nRc = rcs.filter(d => d.is_new).length;
            $('#newRc').text(nRc).toggleClass('d-none', !nRc);
            fill('rc', tRc, rcs.map((d, i) => [i + 1, esc(d.number || d.name) + newChip(d), invLink(d.invoice_number, d.invoice_url), dmy(d.date), dmy(d.uploaded_at), gear(d.url)]), L.eRc);
            cards('#cardsReceipts', rcs, d => `<div class="col-12"><div class="card border-0 shadow-sm"><div class="card-body p-3">
                <div class="d-flex justify-content-between"><span class="fw-bold">${esc(d.number || d.name)}${newChip(d)}</span><small class="text-muted">${dmy(d.date || d.uploaded_at)}</small></div>
                <div class="small">${esc(L.invoiceLbl)} ${invLink(d.invoice_number, d.invoice_url)}</div></div>${cardBtn(d.url)}</div></div>`);
        });
    }

    function contractActions(c) {
        let it = '';
        if (c.view_url) it += `<li><a class="dropdown-item py-2 rounded" href="${esc(c.view_url)}" target="_blank" rel="noopener"><i class="bi bi-eye text-primary me-2"></i>${L.view}</a></li>`;
        if (c.state === 'awaiting_customer') it += `<li><button class="dropdown-item py-2 rounded" data-sign="${c.contract_id}"><i class="bi bi-pen text-primary me-2"></i>${L.sign}</button></li>`;
        return it ? `<div class="dropdown d-flex justify-content-end"><button class="btn btn-sm btn-outline-primary dropdown-toggle shadow-sm px-2" type="button" data-bs-toggle="dropdown"><i class="bi bi-gear-fill me-1"></i></button><ul class="dropdown-menu dropdown-menu-end shadow border-0 p-2">${it}</ul></div>` : '';
    }
    const cBadge = st => { const m = { signed: ['#052c65', '#fff'], awaiting_customer: ['#0d6efd', '#fff'], awaiting_bjp: ['#e9ecef', '#495057'] }; const [b, f] = m[st] || ['#e9ecef', '#495057']; return pill(L[st] || st, b, f); };
    function loadContracts() {
        $.getJSON(API, { action: 'contracts' }).done(r => {
            if (!r.success) return;
            const list = r.contracts || [];
            const toSign = list.filter(c => c.state === 'awaiting_customer').length;
            $('#contractsToSign').text(toSign).toggleClass('d-none', !toSign);
            tile('#tileCon', toSign, toSign ? L.signNow : L.nothingSign, toSign > 0);
            fill('con', tCon, list.map((c, i) => [i + 1, esc(c.code), esc(c.service), esc(c.period), dmy(c.period_start), dmy(c.period_end), cBadge(c.state), contractActions(c)]), L.eCon);
            cards('#cardsContracts', list, c => `<div class="col-12"><div class="card border-0 shadow-sm"><div class="card-body p-3">
                <div class="d-flex justify-content-between"><span class="fw-bold">${esc(c.code)}</span>${cBadge(c.state)}</div>
                <div class="small">${esc(c.service)} · ${esc(c.period)}</div><div class="small text-muted">${dmy(c.period_start)} → ${dmy(c.period_end)}</div></div>
                ${(c.view_url || c.state === 'awaiting_customer') ? `<div class="card-footer bg-white border-top p-0"><div style="display:flex;gap:4px;padding:6px;">
                    ${c.view_url ? `<a class="btn btn-sm btn-outline-primary" style="flex:1;padding:3px 4px" href="${esc(c.view_url)}" target="_blank" rel="noopener"><i class="bi bi-eye"></i></a>` : ''}
                    ${c.state === 'awaiting_customer' ? `<button class="btn btn-sm btn-primary" style="flex:1;padding:3px 4px" data-sign="${c.contract_id}"><i class="bi bi-pen"></i></button>` : ''}
                </div></div>` : ''}</div></div>`);
        }).fail(() => tile('#tileCon', '—', L.unreachable, false));
    }
    $(document).on('click', '[data-sign]', function () {
        const id = $(this).data('sign');
        // Open the window first (a popup opened after an AJAX call is blocked), then point it at the signing page.
        const w = window.open('', '_blank');
        if (w) w.document.write(`<p style="font-family:sans-serif;padding:20px">${L.opening}</p>`);
        $.ajax({ url: API, type: 'POST', dataType: 'json', data: { action: 'contract_sign', _csrf: CSRF, contract_id: id } })
            .done(r => { if (r.success && r.sign_url) { if (w) w.location.href = r.sign_url; else window.location.href = r.sign_url; }
                         else { if (w) w.close(); Swal.fire({ icon: 'error', title: L.error, text: r.message }); } })
            .fail(x => { if (w) w.close(); Swal.fire({ icon: 'error', title: L.error, text: (x.responseJSON || {}).message || L.unreachable }); });
    });

    // The catalog opens on the plan the company is on, so it waits for status.
    loadStatus().always(loadPlans); loadDocs(); loadContracts();
});
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../../../footer.php'; ?>
