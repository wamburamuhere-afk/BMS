<style>
        /* ── PRINT FOOTER (shared — includes/print_footer_css.php) ──
           One line (2026-12-22): "This document was Printed by … on …" and
           "Powered By BJP Technologies …" side by side with a light "|"
           between them, not stacked. !important so a page's own older
           .print-footer rules can't stack it again; z-index keeps it drawn
           above the page content on every printed page. */
        .print-footer {
            position: fixed;
            bottom: 0; left: 0; right: 0;
            height: 16px;
            background: #fff;
            border-top: 1px solid #dee2e6;
            padding: 0 22px;
            text-align: center;
            display: flex;
            flex-direction: row !important;
            flex-wrap: nowrap !important;
            justify-content: center !important;
            align-items: flex-end !important;
            white-space: nowrap !important;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }
        .print-footer p { margin: 0; font-size: 7px; color: #2c3e50; line-height: 1; display: inline !important; white-space: nowrap !important; }
        .print-footer .brand { font-size: 7px; color: #3498db; font-weight: 600; print-color-adjust: exact; -webkit-print-color-adjust: exact; }
        .print-footer p.brand::before { content: "|"; color: #adb5bd; font-weight: 400; margin: 0 5px; }
        .footer-spacer { height: 12px; }

        @media print {
            .print-footer { z-index: 9999 !important; }
            body { padding-bottom: 4mm !important; }
            .footer-spacer { display: none !important; }
        }
</style>