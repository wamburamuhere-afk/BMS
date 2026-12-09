# BMS Mobile View Plan

**Status:** APPROVED 2026-12-08. Phase 0 (foundation) and Phase S DONE on branch
`feat/mobile-view`. Smart POS decisions recorded 2026-12-09 (§S). Phases 1–6 not started.
**Date:** 2026-12-08 (plan), 2026-12-09 (Smart POS review + Phase 0)
**Scope:** phone view only (screens narrower than 768px). **The desktop view must not change at all.**
**Source:** a scan of 313 page files: 190 well done, 97 not done, 26 partial plus 7 partial with info blocks.

> **Read this file before starting any phase.** It says what to keep, how to build each kind of fix, and how to prove that the desktop did not change.
>
> **Smart POS is locked.** Read §S first: the owner reviewed every Smart POS screen on a phone and chose
> to keep 37 of 40 exactly as they are. Only the 3 changes listed in §S.2 are allowed in Smart POS.

---

## 0. The golden rules (apply to every phase)

### 0.1 The desktop stays exactly as it is
1. **Never edit or delete an existing CSS rule.** New CSS goes only inside
   `@media (max-width: 767.98px) { … }`.
2. **Never remove, reorder or rename existing HTML, columns, buttons or ids.** A fix may only:
   - add a class (e.g. `bms-stack-mobile`)
   - add a `data-*` attribute (e.g. `data-bms-cards="auto"`, `data-label`)
   - add an `id` to a table that has none
   - add `modal-fullscreen-sm-down` to a `.modal-dialog`. Bootstrap applies it only below 576px.
3. **New JavaScript does nothing on desktop.** Each new behaviour starts with
   `if (!window.matchMedia('(max-width: 767.98px)').matches) return;` and listens for
   resizes, so a desktop window that is made narrow and wide again comes back to the
   original table.
4. **No Table/Card toggle buttons on desktop for the new modes.** The current
   `bms-mobile-cards.js` puts toggle buttons on desktop for DataTables. That stays as it is
   for existing pages, but the new modes (`auto`, `stack`, `fit`) must **not** add any
   button or element that is visible on desktop.
5. **Print stays the same.** Every new element gets `d-print-none`, and every table prints
   as a table (this already works in `responsive.css` §print).
6. **Smart POS is not touched** except the 3 approved changes in §S.2. That covers every
   Smart POS-only page (till, restaurant, Who Owes Me, POS settings…) **and** every shared page
   Smart POS opens from its menu (customers, suppliers, products, expenses, shops, reports…),
   because a change there also changes what Smart POS users see. Pages in §S.4 (HR, profile)
   need the owner's OK first.
7. **No change to business logic, posting, calculations or saving.** Mobile work is layout
   only. Form inputs keep their `name`s and stay inside the same `<form>` and `<tr>`, so what
   is posted does not change.

### 0.2 How the "desktop did not change" proof works (every phase)
- **Before** changing a page: take a screenshot at **1366×768** and at **1920×1080**
  (Chrome, signed in, real data), and save the page's desktop HTML after load.
- **After** the change: take the same screenshots. They must match pixel for pixel, apart
  from live data such as clocks. The DOM may differ only by added classes, `data-*`,
  `id`s, and hidden phone containers (`d-none` on desktop).
- Add the page to `tests/mobile_view_pages.inc.php` (file → table → class). The CLI test
  `tests/test_mobile_view_cli.php` then checks that the table has its phone class, that
  every rule in `assets/css/bms-mobile.css` sits inside the `max-width: 767.98px` media
  query, and that the page kept every `<th>`, `<td>`, `id` and form field `name` it had on
  `origin/main` (set `MOBILE_VIEW_BASE` to compare with another branch).
- Tools used in Phase 0 (local, not in the repo): a php -S server per worktree (original
  code and new code side by side) plus a headless-Chrome CDP script that takes full-page
  screenshots and pixel-diffs them. Chart animations and `Math.random` are frozen so the
  only noise left is server-made numbers (invoice/receipt numbers) and one scrolling strip
  on the dashboard; prove noise by diffing the original against itself.

### 0.3 How the "phone works" proof works (every page)
- Open the page at **390px** width (CDP / iframe method, see memory
  `reference_worktree_browser_testing.md`).
- Check that:
  - nothing runs off the right edge (`document.documentElement.scrollWidth <= 390`)
  - every button that exists on desktop can be reached and works on the phone
  - forms can add a line, change qty/price, see the totals, and **save**: a real
    create/save from end to end, as required by the project's testing rules
  - the page also works in Swahili (labels come from the `<th>` text, so they translate
    automatically).

---

## S. Smart POS decisions (owner review, 2026-12-09)

The owner asked that **nothing related to Smart POS (retail and restaurant) changes** unless
they approve it. Every Smart POS screen was recorded at phone width (390px) on the current
system and reviewed in the artifact **"Smart POS phone review"**
(https://claude.ai/artifact/8tyRULQGA1r3fv3tzyxYwg, choices saved in its `choices` collection).

**Result: 40 screens checked. 37 KEEP AS IS, 3 IMPROVE.** Most Smart POS screens already have
their own phone layout; the code scan in the first audit over-reported several of them
(restaurant sales report, Who Owes Me, sales by cashier fit at real phone width).

### S.1 Keep exactly as they are (never change, phone or desktop)
| Group | Screens (route → file) |
|---|---|
| Smart POS · Retail | `pos` (till: `pos/pos.php`, `pos_modals_new.php`, `pos_scripts_new.php`), `shop_online_orders`, `pos/credit-customers` (`pos/pos_credit_customers.php`), `receive_stock`, `pos_user_sales_report`, `pos_profit_report`, `pos/price-groups` |
| Smart POS · Restaurant | the till in a restaurant shop, `restaurant` (home), `restaurant/tables-board`, `online_orders`, `restaurant/kitchen-dashboard`, `restaurant/reservations`, `restaurant/menu`, `restaurant/cooking`, `restaurant/modifier-group`, `restaurant/sales-report`, `restaurant/waste-report`, `restaurant/cooking-report`, `restaurant/purchases` — i.e. **all of `app/bms/restaurant/`** |
| Shared with full BMS (opened from the Smart POS menu) | `dashboard`, `customers`, `customer_details`, `suppliers`, `products`, `product_view`, `categories`, `services`, `expenses`, `expense_details`, `warehouses` (Shops), `warehouse_view` (incl. `stock/warehouse_batches_tab.php`), `sales_report`, `purchase_report`, `inventory_report`, `expense_report`, `product_analysis` |
| Same flows (not separately reviewed; treat as kept) | `product_edit`, `product_create`, `service_view`, `customer_import`, `product_import`, `edit_customer`, `edit_expense` |

### S.2 The 3 approved Smart POS changes (Phase S)
| # | Page | Change (phone only) | Must stay the same |
|---|---|---|---|
| S1 | `pos/zreport` → `app/bms/pos/zreport.php` | The page has no viewport meta, so phones show the desktop page shrunk to ~40%. Add `<meta name="viewport" content="width=device-width, initial-scale=1">` and an `@media (max-width: 767.98px)` block in the page's own `<style>`: body padding 12px, 14px text; the **Transactions** table (6 columns) shows each row as a small block (label: value), labels from the `<th>` text. | Desktop look (the meta changes nothing ≥768px), the printed Z-report, every figure. Mock-up: `after_pos_zreport.jpg` in the review artifact. |
| S2 | `pos_config_settings` → `app/constant/settings/pos_config_settings.php` | Only the **Registers / Tills** table: add `bms-cards-mobile` (+ an `id`). Each till becomes a card: name on top, code / shop / location / status, edit + deactivate buttons in the footer. | Every setting above it, the Save button, the desktop table. Mock-up: `after_pos_config_settings.jpg`. |
| S3 | `supplier_details/<id>` → `app/bms/Suppliers/supplier_details.php` | Only the **Expenses** tab table `#supExpensesTable`: add `bms-cards-mobile`. Check first whether it is a DataTable: if yes, the global DataTable cards (`bms-mobile-cards.js`) may already try to build cards — use one system only (`data-bms-cards="off"` + `bms-cards-mobile`, or let the DataTable cards handle it). | All other tabs (Projects, Bills, POs, Payments, Audit, Stock Received), desktop. Mock-up: `after_supplier_details.jpg`. |

**Phase S result (2026-12-09):**
- S1 Z-Report: DONE. Viewport meta + phone block in the page's own `<style>` (`@media screen and (max-width: 767.98px)`), transactions and "Recorded later" as blocks (`table.zr-stack`, `data-label` on each cell). Desktop 1366/1920 and print (A4 718/794px) pixel-identical.
- S2 POS Settings tills: DONE. `#registersTable` + `bms-cards-mobile`.
- S3 Supplier Expenses tab: **NO CHANGE NEEDED.** `#supExpensesTable` is a DataTable and the existing global DataTable cards (`bms-mobile-cards.js`) already show it as cards at 390px with no sideways scroll; the first audit measured it before the tab loaded. Adding `bms-cards-mobile` would draw a second set of cards. The shared `includes/tables/expenses_table.php` is also used by the kept Expenses page, so it stays untouched.
- Also: `bms-mobile.css` and `bms-mobile-tables.js` now use `screen and (max-width: 767.98px)`, so a printed page (A4 is ~720px wide) keeps the desktop table.

Tests for Phase S: add the 3 tables to `tests/mobile_view_pages.inc.php`; desktop pixel-diff
of the 3 pages at 1366/1920 (must be identical); phone 390px shots match the mock-ups; the
Z-report still prints the same (print preview diff).

### S.3 Not a phone issue, found during the review
- `product_view` has a JavaScript error on load (`SyntaxError: Invalid or unexpected token`),
  on desktop too, so some buttons on that page may not work. **Owner chose Keep (layout).**
  The bug is separate: fix it only if the owner asks, as its own change.

### S.4 Shared pages NOT in the review — ask the owner before touching
The HR menu is shown in Smart POS as well, so these pages are also shared:
`pos/employee_details.php`, `pos/my_hr.php`, `pos/payroll.php`, `pos/trainings.php`,
`pos/hr_performance.php`, `pos/hr_checklists.php`, `pos/recruitment.php`,
`pos/leave_reports.php`, `pos/statutory_remittances.php`, `pos/payroll_settings.php`, and
`constant/profile/profile.php` (every user). They stay in Phases 1, 4 and 5 below, marked
**ASK FIRST**: show the owner a before/after (same review-artifact format) and wait for Yes.

---

## 1. The tools we build once (Phase 0, foundation) — DONE

All four tools live in **two new shared files** that `header.php` loads after the existing
ones:
- `assets/css/bms-mobile.css`: every rule inside `@media (max-width: 767.98px)`
- `assets/js/bms-mobile-tables.js`: does nothing on desktop

The existing `bms-mobile-cards.js` and `responsive.css` are only extended where needed
(see 1.5). Their current behaviour for the 190 good pages stays the same.

### Tool A: **Cards** for read-only lists (`class="bms-cards-mobile"`) — as built
**Use for:** a plain HTML table (not a DataTable) that is a *list of records*, e.g.
Payment History, Recent Sales, Login History, superadmin lists.
**How (changed from the first draft):** add `bms-cards-mobile` to the `<table>`. On a phone the
CSS turns **the real `<tr>` into a card**: the first real column (`td.bms-cell-title`) is the
title bar, other cells are "label: value" lines, the S/No column is hidden, and the actions
cell (`td.bms-cell-actions`: header "Actions"/"Vitendo"/`t('Actions')`, or a header-less cell
holding only buttons) becomes the card footer. Classes and `data-label` are set by
`bms-mobile-tables.js`, on phones only.
**Why not copied cards:** the old builder clones rows into separate cards, so page click
handlers bound to the table stop working from a card (trap §7.1). Row cards keep every
button, dropdown and handler where it is, need no JS per page, and also work on the
superadmin pages (which load jQuery late).
**Keep:** the table itself and all its buttons.

### Tool B: **Stacked rows** for item-entry tables (`class="bms-stack-mobile"`)
**Use for:** create/edit forms with item lines (invoice, quotation, SO, PO, GRN, DN, DO,
credit/debit notes, returns, journals, receive payment allocation).
**Why not cards:** these rows hold live inputs (qty, price, tax, Select2 product) and row
JavaScript (totals, delete row). Moving them into cards would break that. Stacked rows keep
**the same `<tr>` and the same inputs**. Only the CSS changes on phones:
- each `<tr>` shows as one bordered block (a "line card")
- each `<td>` shows as one row: label on the left, input on the right, full width
  (a cell holding an `.input-group`, Select2, textarea or a plain select puts its label
  above and the field at full width; `td.bms-cell-wide` forces that)
- the label comes from `data-label`, which the JS copies from the matching `<th>`
- `<thead>` is hidden on phones
- the delete/remove button cell lines up on the right at the bottom of the block (the
  global phone CSS keeps it a 46px touch target)
- a `MutationObserver` labels new rows when "Add Item" is pressed
**Keep:** every input, name, id, row handler, the footer totals (`<tfoot>` stacks the
same way, totals right-aligned), and the "Add Item" button (full width on phones).
**Desktop:** the `data-label` attribute is invisible, and the CSS only works below 768px.

### Tool C: **Fit** for narrow statements and info tables (`class="bms-fit-mobile"`)
**Use for:** financial statements and key–value tables that have only 2–4 columns but
overflow because of `white-space: nowrap`, wide padding or long names (Balance Sheet,
Trial Balance, P&L, Cash Flow, reconciliation statement, field visit info blocks).
**How:** on phones, account names wrap, numbers stay on one line and right-aligned, the
font is 0.82rem, the padding is smaller and the indent levels are kept. **No sideways
scroll.** If a statement has more than 4 numeric columns (e.g. Trial Balance Dr/Cr ×
opening/period/closing), use **Tool B in read-only mode**: each account becomes a block
with its amounts listed under it.
**Keep:** the order of rows, subtotal/total row styling and the bold totals.

### Tool D: **Phone guards** (opt-in per page, nothing global)
In `bms-mobile.css`:
- `.bms-mw-100` on an element with a fixed desktop width (invoice 500px, project_view
  650px, chart of accounts 480px): full width on phones
- `.bms-popup-mobile` next to `.product-search-results` (the floating product search on
  invoice / quotation / SO / PO / GRN / LPO / returns forms): spans the phone screen
  (left/right 8px, max 55vh, wrapping cells). Tested on invoice_create in Phase 0.
- popups: add `modal-fullscreen-sm-down` to `.modal-dialog` in the pages being fixed,
  so wide popups (Select Products, Bulk Preview, More Details) use the full phone screen
- button rows (`.card-header .d-flex`) wrap instead of overflowing
- Select2 dropdowns are full width inside phone forms

### 1.5 What Phase 0 actually changed (commit on `feat/mobile-view`)
- NEW `assets/css/bms-mobile.css` (all rules inside `@media (max-width: 767.98px)`).
- NEW `assets/js/bms-mobile-tables.js` (vanilla JS; returns at once on desktop; labels
  cells; MutationObserver for rows added later, phone only).
- `header.php`: loads both files; adds `'Actions' => t('Actions')` to `window.BMS_T` so the
  actions column is found in Swahili too.
- `core/superadmin_ui.php`: superadmin header loads both files.
- NEW `tests/test_mobile_view_cli.php` + `tests/mobile_view_pages.inc.php` (empty list).
- `bms-mobile-cards.js` is **not** changed (the old DataTable cards stay as they are).
- Proof: desktop 1366 + phone 390 pixel-diffs of dashboard, pos, pos_config_settings,
  customers, invoices, supplier_details, restaurant/menu are identical to `origin/main`
  (apart from the proven noise above). No page has the new classes yet, so nothing visible
  changed anywhere.

**Next session starts with:** Phase S (owner-approved Smart POS changes) or Phase 1.

---

## 2. Phase 1: pages that spill off the screen (5 pages, worst first)

| Page | Table(s) | Fix |
|---|---|---|
| `app/bms/pos/hr_checklists.php` **ASK FIRST** | checklist items (JS-built) | Tool A (cards keep the tick/undo buttons) |
| `app/bms/pos/recruitment.php` **ASK FIRST** | Interviews | Tool A |
| `app/bms/operations/project_financial_report.php` | 3 analysis tables | Tool C (2–4 cols) or Tool B read-only (wider) |
| `app/constant/accounts/edit_journal.php` | Debits, Credits | Tool B (same as add_journal) |
| `app/constant/settings/notification_rules.php` | people/rule table (JS-built) | Tool A |

**Phase 1 result (2026-12-09), non-HR pages:**
- `edit_journal.php`: DONE. Debits/Credits tables `bms-stack-mobile`; the Account cell is `bms-cell-wide` (full-width dropdown), also in the Add Row template. Real save tested on a phone (added a debit and a credit row, saved, 2+2 lines stored, then restored). Desktop 1366/1920 pixel-identical.
- `project_financial_report.php`: DONE. It is a stand-alone page with no viewport tag (phone showed it at 980px). Added viewport meta + `bms-cards-mobile` on its 3 tables + a small phone block. Desktop and print identical (print differs only by the clock time).
- `notification_rules.php`: NO CHANGE NEEDED. At 390px nothing overflows and the page reads fine (the first audit over-reported it).
- `hr_checklists.php`, `recruitment.php`: still ASK FIRST.

**Excluded:** every Smart POS page (§S.1). `restaurant/sales_report.php` was removed from this
phase: it fits at real phone width and the owner chose Keep. HR pages here are **ASK FIRST** (§S.4).

---

## 3. Phase 2: create/edit forms with item lines (Tool B, 24 pages)

| Page | Table to stack | Notes |
|---|---|---|
| `invoice/invoice_create.php`, `invoice_edit.php` | `#itemsTable` + totals table | also clear the 500px fixed width on phones |
| `sales/quotations/quotation_form.php` | `#itemsTable` + order-discount table | |
| `sales/sales_order_create.php`, `sales_order_edit.php` | items + totals | |
| `sales/credit_notes/credit_note_create.php`, `credit_note_edit.php` | `#cnItems` / line items | |
| `sales/sales_returns/sales_return_create.php`, `sales_return_edit.php` | items to return | keep the "return qty" input and the max-qty check |
| `sales/lpo/lpo_create.php` | `#itemsTable` + totals | |
| `purchase/purchase_order_create.php` | `#itemsTable` + totals | |
| `purchase/rfq_create.php` | `#itemsTable` | |
| `purchase/debit_notes/debit_note_create.php`, `debit_note_edit.php` | line items | |
| `purchase/edit_nip_materials.php` | `#editNipCompTableMain` | |
| `grn/grn_create.php`, `grn_edit.php` | `#itemsTable`, Inspected By | |
| `grn/dn_create.php`, `dn_outbound.php` | `#dnItemsTable` (drop its 560px min-width on phones) | |
| `grn/do_create.php` | materials to deliver | |
| `constant/accounts/add_journal.php` | `#debitAccountsTable`, `#creditAccountsTable` | the Dr = Cr balance line stays visible (sticky at the bottom on phones) |
| `constant/accounts/receive_payment.php` | `#allocTable` | the "Allocated / Unapplied" figures stay visible |
| `crm/crm_import_leads.php` (customer/product import: kept, §S.1) | preview tables | Tool A read-only (preview = list); the mapping guide uses Tool C |

**Phase 2 result (2026-12-09): DONE for 17 files.**
- `bms-stack-mobile` added to the item table of: invoice_create/edit, sales_order_create/edit, quotation_form (quotation_create/edit), lpo_create, purchase_order_create, rfq_create, grn_create/edit, dn_create, dn_outbound, credit_note_create/edit, debit_note_create/edit, edit_nip_materials, receive_payment. `bms-popup-mobile` added to the product-search popup of invoice, sales order, quotation, LPO, PO and GRN forms (it spans the phone screen instead of a fixed 500px box).
- Already fine on a phone, left alone: `sales_return_create`, `do_create`, `add_journal` (measured at 390px: nothing overflows).
- Measured before/after at 390px: tables were 450-815px wide inside a 270-350px area; after the change no page scrolls sideways.
- Real save on a phone: invoice_create (customer + warehouse + product from the popup + qty 2 → pending invoice 1,800 saved with 1 line; test invoice then removed). Edit Journal save was tested in Phase 1.
- Desktop 1366/1920 pixel-identical on all 17 pages, apart from randomly generated document numbers (invoice/SO/quotation/GRN number).
- **Not verified with real data (no suitable local record):** credit_note_edit, debit_note_edit (only *pending* notes can be edited; all local ones are paid), edit_nip_materials. They use the same table class and the same CSS as the verified credit_note_create/debit_note_create; check them once on a real pending note.
- `tests/test_mobile_view_cli.php` fixed: it now reads only real HTML `id`/`name` attributes (it used to read JS text like `?id=`) and tolerates PHP `?>` inside a table tag.

**What to keep on every form:** Select2 product search (full width), the Add Item button,
row delete, live totals, tax lines, the Save/Draft buttons and the page's validation.
**Test:** for each form, create **and** save a real record at 390px, then open it at
1366px and check it matches a record made on desktop.

---

## 4. Phase 3: view/detail pages (26 pages)

The rule: **item lines on a document view → Tool B read-only. Record lists → Tool A.
Info blocks → Tool C.**

| Page | Fix |
|---|---|
| `invoice/invoice_view.php` | Items → B; Payment History → A |
| `invoice/received_invoices_view.php` | both → B/A |
| `sales/quotations/quotation_view.php`, `sales/sales_order_view.php`, `sales/lpo/lpo_view.php` | Items → B; extra lists → A |
| `sales/credit_notes/credit_note_view.php`, `sales/sales_returns/sales_return_view.php` | Items → B |
| `purchase/purchase_order_details.php`, `purchase_return_view.php`, `rfq_view.php`, `debit_notes/debit_note_view.php`, `view_nip_materials.php` | Items → B |
| `grn/grn_view.php`, `grn/dn_view.php`, `grn/do_view.php` | Items → B; "Delivery Notes Issued" → A |
| `customer/customer_group_details.php` | Recent Members → A |
| `constant/accounts/journal_details.php`, `transaction_details.php` | Ledger Entries → B read-only (Account / Dr / Cr) |
| `constant/accounts/cash_register_details.php` | Transactions Log → A |
| `operations/warehouse_stock_view.php` | 5 tabs → A (tabs become scrollable pills on phones) |
| `operations/project_view.php` | 25 tables: lists → A, item/scope/IPC/DO editors in popups → B, planning/milestones → A; clear the 650px width. **Done as a separate sub-phase (3b)** because it is the largest page. |
| `tenders/tender_boq.php` | BOQ bill → B (editable cells keep working) |
| `tenders/tender_materials.php` | → B |
| `purchase/purchase_returns.php` | Return Items in create/edit popups → B |

---

**Phase 3 result (2026-12-09), 3a = document views: DONE. 3b = project_view: DONE.**
- Item/ledger lists changed to phone cards (`bms-cards-mobile`): invoice_view, sales_order_view, quotation_view, credit_note_view, sales_return_view, debit_note_view, grn_view, dn_view, purchase_return_view, tender_materials, cash_register_details (Transactions Log), journal_details (Ledger Entries). Before: the Total column and all totals amounts were cut off on a phone.
- New helper `bms-wrap-mobile` (phone-only `flex-wrap`) used on the header rows of invoice_view, sales_order_view, purchase_return_view: the title and the action buttons were in one non-wrapping row, so the page was laid out 517-865px wide and the buttons and top bar were clipped.
- Measured at 390px and found already fine, left alone: lpo_view, purchase_order_details, rfq_view, do_view, received_invoices_view, view_nip_materials, customer_group_details, tender_boq, transaction_details, warehouse_stock_view (DataTables → existing cards).
- Desktop 1366/1920 pixel-identical on all 12 changed pages; print (A4) identical except the 'Printed at HH:MM:SS' clock.
- **Existing bug, NOT phone-specific, left alone (desktop must not change):** the Purchase Returns list shows the Supplier column as text with tags (`<Strong>Mengi</Strong><Br>…`) on desktop and phone. Cause: `api/get_purchase_returns.php` returns the supplier as HTML (`<strong>…</strong><br><small>…</small>`) and `assets/js/tables/bms-purchase-returns-table.js` runs it through `caseFormatJs`, which escapes it. Fix only if the owner asks.
- Not checked with real data: tender_boq (no BOQ rows locally), purchase_returns create/edit popups (Return Items tables).

**3b project_view result (2026-12-09):** tested by clicking all 58 tabs at 390px (the Projects module has to be on: setting `enable_projects`=1; I switched it on locally and back off).
- Overflowed and fixed: Planning (`#planningTable`, stack; the task-name cell is `bms-cell-wide`), Attendance (stack; the Present/Late/Absent button row wraps), Leaves (cards), Project Staff (cards). New CSS: `.btn-group` inside stacked/card cells wraps.
- Not changed: Milestones, Reporting, Performance (they already switch to the old card system once they hold data; they only looked wide when empty), and every DataTable tab (existing cards).
- Desktop 1366 pixel-identical for the default view and the planning, attendance and leaves tabs; print identical except the clock text.
- Local data has no milestones, staff or attendance rows, so those were checked with sample rows pushed in by script (`renderProjectAttendanceDay`, `addPlanningTaskRow`); re-check once on a real project.

## 5. Phase 4: partial pages (finish the missing tables, 27 pages)

Only the ❌ tables are changed. The ✅ tables are already fine and must not be touched.

| Page | Fix only these tables |
|---|---|
| `activity_log.php` | uarTable, "Time in System" → A |
| `customer/customer_group_members.php` | "Select Customers to Add" popup → A + fullscreen popup |
| `invoice/income_statement.php` | main statement `#reportTable` → C |
| `operations/assets.php` | second table → A |
| `operations/inspection_view.php` | Inspectors → A |
| `pos/hr_performance.php` **ASK FIRST** | 2 popup tables → A + fullscreen popup |
| `pos/payroll.php` **ASK FIRST** | Auto-approve results → A |
| `pos/statutory_remittances.php` **ASK FIRST** | Summary by Tax → C |
| `pos/trainings.php` **ASK FIRST** | Participants → A |
| `purchase/nip_materials.php` | add-materials table, components → B |
| `purchase/view_material_list.php` | More Details popup, components → B + fullscreen |
| `sales/quotations/quotations.php` | "Requests from systems" `#srTable` → A |
| `stock/stock_adjustments.php` | Adjustment Summary → C; Bulk Preview → A + fullscreen |
| `stock/stock_transfers.php` | Select Products popup → B + fullscreen |
| `tenders/tenders.php` | Assign staff table → A |
| `constant/accounts/account_details.php` | Summary → C; Payable/Receivable sub-ledgers → A |
| `constant/accounts/budget.php` | Budget Breakdown `#budgetItemsTable` → B |
| `constant/accounts/budget_details.php` | Planned Items → A; saved-expense table → A |
| `constant/accounts/chart_of_accounts.php` | popup table → A; 480px width → Tool D |
| `constant/accounts/petty_cash.php` | popup table → A |
| `constant/document/e_signatures.php` | documents select table → A |
| `constant/settings/user_roles.php` | Access Log → A. **Roles matrix**: special case, sticky first column + module rows as collapsible blocks, phones only |
| `pos/employee_details.php` **ASK FIRST** | 7 history tables → A |
| `pos/my_hr.php` **ASK FIRST** | 10 tables → A |
| `operations/asset_view.php` | Maintenance / Change History → A; the spilling table → C |
| `tenders/tender_view.php` | Assigned Staff, Audit Trail → A |
| `constant/accounts/reconciliation_details.php` | Matching Worksheet → A **with the tick box in the card**; Bank Adjustments → A |
| `field_reports/field_visit_details.php` | info blocks → C (check first); "Visits to this customer" → A |

---

## 6. Phase 5: reports, settings, superadmin (26 pages)

| Page | Fix |
|---|---|
| `invoice/reps/balance_sheet.php`, `invoice/reps/trial_balance.php`, `constant/accounts/trial_balance.php` | C (2–4 cols) / B read-only (wider Trial Balance) |
| `invoice/reps/general_ledger.php` | B read-only (date, ref, account, Dr, Cr, balance per block) |
| `invoice/reps/daily_sales.php`, `sales_customer.php`, `stock_value.php`, `low_stock.php`, `journal_mappings.php` | A |
| `constant/reports/books_health.php` | 3 tables → A |
| `operations/project_budget_report.php` | Category-wise Performance → A |
| `crm/crm_reports.php` | 7 tables → A (or C where 2–3 cols) |
| `pos/leave_reports.php` **ASK FIRST** | Departmental Distribution → C |
| `pos/payroll_settings.php` **ASK FIRST** | Tax Brackets → A (edit/delete in the card footer) |
| `constant/profile/profile.php` **ASK FIRST** | Login History → A |
| `constant/settings/ai_settings.php` | Recent AI Usage → A |
| `constant/settings/_notification_settings_panel.php` | Notification Log → A |
| `constant/settings/billing.php` | 5 tabs → A |
| `superadmin/ai.php`, `enquiries.php`, `module_requests.php`, `support.php`, `tenant_view.php`, `plans.php` | all lists → A; popups fullscreen |

---

Moved out of Phases 3–5 by the Smart POS review (§S): product_view, service_view,
pos_credit_customers, warehouse_batches_tab, customer_details, warehouse_view,
pos_user_sales_report, expense_details (kept); pos_config_settings and supplier_details
(only the approved tables, Phase S).

---

## 7. Traps (read before each phase)

1. **Clicks bound to the table.** Cards sit *outside* the `<table>`, so
   `$('#tbl').on('click', '.btn', …)` never fires from a card. Change such handlers to
   `$(document).on('click', '#tbl .btn, #tbl-bms-cards .btn', …)`. This is the only
   allowed JS change, and it behaves the same on desktop.
2. **Empty `<th></th>`** drops the actions column from cards. Give it hidden text (§1.5).
3. **Two card sets.** A page with its own `#cardView` turns off auto cards page-wide.
   Tables with custom cards under other ids need `data-bms-cards="off"`.
4. **JS-built tables** (template strings): add the id / class / `data-*` inside the
   template, and call the card refresh after the HTML is inserted.
5. **Global CSS traps** (from the restaurant work): `.btn` min-width 85px, `th`
   centred `!important`, 12px root font. Phone rules must work with these, not
   remove them.
6. **Footer modal auto-close** (`footer.php` closes a modal after a successful POST):
   popups with several saves need `data-no-autoclose="true"`. Don't change it, just
   be aware of it.
7. **Swahili:** labels come from the `<th>` text, which is already translated. Never
   hard-code English labels in `data-label`.
8. **Smart POS check:** before touching a file under `app/bms/pos/` or
   `app/bms/restaurant/`, confirm it is not a Smart POS till screen.

---

## 8. Way of working (from the project rules)

- **Before each phase:** re-scan with the audit script (it ranks every table as
  cards / fits / scroll / spills) to catch anything missed or mislabelled, and update
  this plan.
- One branch for the whole job, `feat/mobile-view`, off `develop`, in a separate
  worktree (other sessions share the repo). **Commit after each fully tested phase;
  push and open one PR into `develop` at the end.**
- `changelog.md`: one entry per phase at commit time (date, files, what changed).
- **After all phases:** tests for the modified parts, a real create/save from end to end
  on a phone, the desktop guard test, and the audit re-scan showing **0 "spills" and 0
  "scroll"** outside the Smart POS exclusions.
- Mobile API doc: not affected (no `api/mobile/**` or `api/pos/**` change).

---

## 9. Summary of phases

| Phase | What | Pages | Tools |
|---|---|---|---|
| 0 | Foundation: shared CSS/JS, desktop guard test — **DONE** | — | A, B, C, D |
| S | Owner-approved Smart POS changes: Z-Report, POS Settings tills (Supplier Expenses: already cards) — **DONE** | 2 | own CSS, A |
| 1 | Pages that spill off the screen (2 HR pages ASK FIRST) | 5 | A, B, C |
| 2 | Create/edit forms with item lines | 24 | B (+A for the CRM import) |
| 3 | View/detail pages (3b = project_view) | 26 | B, A, C |
| 4 | Partial pages: finish the missing tables (6 HR pages ASK FIRST) | 27 | A, B, C |
| 5 | Reports, settings, superadmin (3 pages ASK FIRST) | 26 | A, C, B |
| 6 | Final sweep: re-scan, tests, changelog, PR | all | — |

**Not changed (by rule):** the desktop view of every page; the 190 well-done pages; every
Smart POS screen the owner chose to keep (§S.1, 37 screens + their flows).
