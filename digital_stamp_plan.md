# Digital Stamp — Implementation Plan

**Status:** APPROVED 2026-12-08 — All phases (0–6) done — PR into develop · **Branch:** `feat/digital-stamp` (off `develop`) · **Date:** 2026-12-08

## 1. Goal

A company scans its physical stamp once. Authorised users upload a PDF (or a scanned
JPG/PNG), choose the pages and the position, and download a copy that looks
physically stamped: real size, real ink look, built into the page. Copies,
prints and scans of it stay stamped.

## 2. Agreed decisions (from the user)

| # | Decision |
|---|---|
| D1 | Available to every company using BMS. Switched on and off together with E-Signature: when superadmin closes E-Signature for a company, Digital Stamp closes too. |
| D2 | Admins by default. Other staff only when granted the right in Roles. No approval step. |
| D3 | A dedicated page under Documents (its own menu item), not inside E-Signature and not on invoices or other BMS documents. A document made in BMS is downloaded, then uploaded here. |
| D4 | A stamped page looks physically stamped: no QR code, reference or "digitally stamped" text printed on it by default. |
| D5 | Each stamp has a default size set once (its real size, e.g. 40 mm). It always appears at that size. Admins can resize on a document; other staff cannot. |
| D6 | Works on phone and desktop. |

## 3. What already exists and is reused

| Existing | Use |
|---|---|
| `core/feature_registry.php` → `esignature` entry | Add the new page keys and `api/stamp/` paths to it (D1). |
| `core/permissions.php` page map, `role_permissions`, Roles matrix | New page keys, admin always allowed (D2). |
| `core/signature_cleaner.php` | Base for the background remover. A **stamp variant** is needed: the signature one caps images at 800 px, and rejects images with more than 22 % ink. A round seal can be denser than that, and needs colour kept (blue, purple, red ink). |
| `bmsUploadsDir()` (`core/tenant_bootstrap.php`) | Per-company storage (`uploads/t{id}/…`). |
| `TCPDF/` | Writes the stamped PDF. |
| `assets/js/pdf.min.js`, `interact.min.js` | Page preview, drag and resize on the stamping screen. |
| `api/document/save_signed_pdf.php` hashing pattern | SHA-256 fingerprint before and after, computed on the server only. |
| User's saved signatures (`api/document/get_user_signatures_list.php`) | Optional signature over the stamp: the user's **own** signature only. |
| `.claude/ui-constants.md` | Colours, DataTable, Select2, SweetAlert2, gear action menu, mobile cards (§UI-7). |

## 4. Security model (the stamp is the company's seal — treat it like one)

1. **The raw stamp image is never sent to any browser.** It lives in a folder that
   denies all web access (`Require all denied`, not only the standard
   no-executables guard). The library and stamping screens see only a
   *preview*: lower resolution with a faint "PREVIEW" pattern through it. A
   screenshot of the screen is therefore not usable as a stamp.
2. **The real stamp is applied on the server.** The browser sends only
   instructions (stamp id, page, position, size, tilt, date). The server
   re-checks every one of them before stamping (§8).
3. **Rights checked fresh on every request** with `isAdmin()` / `canX()`, never a
   page variable captured earlier (known BMS trap).
4. **Company isolation:** stamps and history live in each company's own
   database and own upload folder.
5. **No deleting history.** Stamps are archived, not deleted, so every past
   stamping still shows the stamp used.
6. **Everything is logged** in the activity log.

## 5. Rights (page keys)

| Page key | Gives | Default |
|---|---|---|
| `digital_stamp` | **View**: open the page, see and re-download **their own** history. **Create**: stamp documents with stamps they may use, at the default size. | Admins only (admins always pass). |
| `digital_stamp_manage` | **View**: see the Stamp Library and **everyone's** history. **Edit**: upload, edit, archive stamps, set default size and date area, choose who may use each stamp; resize stamps on documents. | Admins only. |
| `digital_stamp_verify` | **View**: **Check a copy** — upload a file and compare it with the stamped copy on record. | Admins only. |

Per stamp, "Who can use it": *everyone with the Digital Stamp right* or *chosen
people only*.

## 6. Data model (new tables, per company database)

**`company_stamps`** — the library
`stamp_id, name, kind (seal/paid/received/approved/other), image_path (cleaned PNG,
protected), original_path (as uploaded, protected), preview_path,
width_mm, height_mm (real size), ink_color (detected, editable), default_opacity
(default 90), date_box_x, date_box_y, date_box_w (optional date area inside the
stamp, as fractions), date_format, use_scope ('all'|'chosen'), status
('active'|'archived'), created_by, created_at, updated_by, updated_at,
archived_by, archived_at`

**`company_stamp_users`** — `stamp_id, user_id` (only when `use_scope = 'chosen'`)

**`stamped_documents`** — one row per download
`stamped_id, reference (auto, e.g. STP-2026-0001, §UI-6), title (original file
name), original_path, original_hash, stamped_path, stamped_hash,
hash_algorithm ('sha256'), page_count, file_size, stamped_by, stamped_at,
ip_address, user_agent`

**`stamped_document_marks`** — one row per stamp placed
`mark_id, stamped_id, stamp_id, page_no, x_mm, y_mm, width_mm, height_mm,
rotation_deg, opacity, date_text (nullable), signature_id (nullable)`

Migrations: legacy-database migration **and** tenant migration (same helper),
idempotent, then rebuild the tenant template (`scripts/build_tenant_template.php`).
Add `stamped_documents` to `TENANT_STORAGE_TABLES()` so stamped files count
toward the company's storage quota.

## 7. Screens

### 7.1 Menu
Documents → **Digital Stamp** (shown when the user has `digital_stamp`).
Two tabs on the page: **Stamp a Document** · **Stamped Documents**, plus a
**Stamp Library** button for managers. Clean URL `documents/digital_stamp`.

### 7.2 Stamp Library (managers)
- Card grid of stamps (desktop: 3–4 per row, phone: 1 per row) with name, kind,
  real size, status, "who can use", gear action menu (Edit, Archive/Restore).
- **Add stamp** wizard:
  1. Upload a scan or photo (JPG/PNG, up to 10 MB). Phone users can take a
     photo directly.
  2. Background is removed; the user sees before/after on a checkered
     background. If the result is poor, a clear message explains how to
     re-take it (plain white paper, good light, straight on).
  3. Enter the **real size** (width in mm; height follows the shape).
     A life-size ruler preview helps check it.
  4. Optional: drag a box over the stamp's date space, choose date format.
  5. Name, kind, who can use it → Save.
- Archiving asks for confirmation; archived stamps cannot be used but stay in
  history.

### 7.3 Stamp a Document
**Step 1 — Upload:** PDF, JPG or PNG, up to 25 MB / 300 pages. JPG/PNG becomes a
one-page A4 PDF (portrait or landscape to fit). Refused with a clear message:
password-protected PDFs, damaged files, other types (Word: "Save as PDF first").

**Step 2 — Place:**
- Page viewer with page thumbnails (desktop: left column; phone: strip at the
  bottom). Fit-to-width rendering, zoom in/out.
- Choose a stamp (Select2 list of stamps this user may use).
- The stamp appears at its **default real size** at the last-used position for
  that stamp, otherwise bottom right.
- Move: drag (mouse or finger), or the **9 position buttons**
  (corners, edges, centre) with a safe margin from the page edge.
- Resize: corner handle, shape kept — **managers only**. For others the handle
  is not shown and the server refuses a different size anyway.
- Tilt: slider −10° … +10° (default a natural −3°) and **Ink strength**
  (light / normal / firm). Available to all users; they do not change size.
- **Pages:** this page · all pages · first · last · custom (e.g. `1, 3, 5-7`).
  The same position is used on each chosen page, measured from the chosen
  corner so it lands correctly on pages of different sizes.
- Optional **date** (date picker; default today) written into the stamp's date
  area in matching ink colour — only if the stamp has a date area.
- Optional **signature**: the user's own saved signature, placed over the stamp.
- **Several stamps** on one document (e.g. seal on the last page, RECEIVED on
  page 1): each placement listed with edit/remove.

**Step 3 — Stamp & download:** "Stamp document" → server stamps → shows a
success panel with **Download**, **Stamp another**, and the reference. The
downloaded name is `<original name>_stamped.pdf`.

**Phone layout:** one step per screen; sticky bottom bar with the main action;
position buttons and settings in a bottom sheet; touch drag; no hover-only
controls; tested at 390 px wide.

### 7.4 Stamped Documents (history)
DataTable on desktop, cards on phone (§UI-7). Columns: reference, document,
stamps used, pages, stamped by, date. Actions: Download stamped copy, Download
original, Details (each placement), **Check a copy**.

**Check a copy:** upload a file; the system compares its fingerprint with the
stamped copy on record and answers "This is exactly the copy stamped on … by …"
or "This file is different from what was stamped".

## 8. Server stamping engine (`core/digital_stamp.php`)

1. Validate: rights (fresh), stamp active and allowed for this user, file is a
   real PDF (magic bytes, not only extension), not encrypted, page numbers
   within range, position inside the page, size equals the default unless the
   user is a manager (and within 10–200 mm), tilt and ink within limits.
2. Import each page at its own size, keeping page rotation and crop area.
3. Place the stamp image at the exact mm position and size, with:
   - **Multiply blend** so text under the stamp shows through like real ink;
   - opacity from Ink strength;
   - the tilt;
   - a light **per-application ink variation** (slightly uneven ink density),
     so no two stampings are pixel-identical, as with a rubber stamp.
4. Write the date text into the date area (ink colour, small slant to match the
   tilt), then the signature if chosen.
5. Everything is flattened into the page content: no annotation, no removable
   layer.
6. Save original + stamped file to the company folder, compute both
   fingerprints, write `stamped_documents` + marks in one database transaction;
   if anything fails, remove written files and report a clear error.
7. Activity log entry.

## 9. The one open technical risk (Phase 0 decides it)

TCPDF writes PDFs but cannot open existing ones. Importing pages needs
**FPDI** (free, MIT licence, works with TCPDF). The free FPDI cannot read some
newer PDFs (compressed cross-reference streams, PDF 1.5+), which many scanners
and Word exports produce. Options, tested in Phase 0:
- **A.** If the server has `qpdf` or Ghostscript, convert such files to a
  readable form first, then FPDI. *(Preferred if available.)*
- **B.** Stamp with **pdf-lib on the server via Node** (already used in the
  browser here; reads all modern PDFs) — only if Node is on the server.
- **C.** Refuse unreadable PDFs with a clear message ("Print to PDF and upload
  again"). Last resort.

Phase 0 tests at least 20 real files (Word export, scanner, phone scan app,
BMS's own PDFs, landscape, mixed page sizes, rotated pages) and the result is
reported before Phase 1 starts.

### 9.1 Phase 0 findings (2026-12-08)

- **Local sample:** 164 real PDFs from `uploads/`. **114 (70 %) use compressed
  cross-reference streams** (112 Word exports, Adobe, PowerPoint): free FPDI
  cannot read them, so FPDI + TCPDF is **rejected**.
- **pdf-lib** (already shipped as `assets/js/pdf-lib.min.js`, v1.x) loaded and
  stamped **164 / 164** files in Node 22, Word exports included, with no new
  library. Multiply blend + opacity confirmed: text under the ink stays
  readable. Rendered with pdf.js to check.
- **User chose this on 2026-12-08** over a paid PHP parser or writing our own PHP
  PDF reader.
- **Engine decision: Option B — a small Node script (`scripts/stamp_pdf.cjs`)
  using the bundled pdf-lib, called from PHP.** PHP keeps all rights checks,
  validation, files and database; Node only draws and saves. Arguments are
  passed as a JSON file (no shell-built strings), with a time limit.
- **Edge cases found, now required in the engine:**
  1. A page **smaller than the stamp** (e.g. an ID-card-sized page): the stamp
     ran over the content. Rule: keep the stamp fully inside the page; if the
     page is too small for the default size, scale it down to fit and tell the
     user.
  2. pdf-lib rotates around the image's bottom-left corner: tilt must be
     applied **around the stamp's centre** so tilting never moves it.
  3. Pages with `/Rotate` or an offset crop box: positions are computed in
     the page's visible box and orientation.
- **Production server checked 2026-12-08:** `disable_functions` is empty
  (`proc_open` allowed for php8.5-fpm); **Node 18.19.1** installed from Ubuntu
  noble (`apt install nodejs`). The script must use nothing newer than Node 18.
  If `node` is missing on any server, the engine reports "server setup needed"
  to admins instead of failing silently.
- **Moved to Phase 2:** tuning the background remover on a photo of the user's
  **real** stamp, and the user's approval of the real ink look (the spike used a
  drawn test stamp).

## 10. Phases

Each phase: re-scout before starting; commit locally when it is fully tested;
push and open one PR into `develop` at the end. `changelog.md` updated at commit.

| Phase | Work | Done when |
|---|---|---|
| **0** | Engine spike: FPDI + option A/B/C on real files; ink look sample (multiply, tilt, variation) shown to the user. **Done — engine = Node + bundled pdf-lib (§9.1); server ready.** | Done 2026-12-08. |
| **1** | Foundation: tables (legacy + tenant migrations, template rebuild), page keys + admin defaults, feature-registry wiring, route aliases, menu item, protected storage folders, storage quota table, Swahili strings. | **Done 2026-12-08** — `tests/test_digital_stamp_cli.php` 90/90; tenant template rebuilt. |
| **2** | Stamp Library: upload, stamp cleaner (colour kept, high resolution, no signature limits), real-size + date area, who can use, archive/restore, previews only. Tune on the user's real stamp photo. | Raw image unreachable by URL; tests pass; user approves the real ink look. |
| **3** | Stamping screen (desktop + phone): upload, viewer, placement, position buttons, pages selector, tilt/ink, date, signature, several stamps. | Works with mouse and touch at 390 px and desktop. |
| **4** | Server engine + download: full validation, stamping, files, fingerprints, transaction, activity log. | Tampered requests (other company's stamp, resize as staff, page 999, archived stamp) all refused. |
| **5** | History + Check a copy, details, re-downloads, own-vs-all visibility. | Cards on phone; check detects a changed file. |
| **6** | Hardening + tests: CLI tests for engine, rights and validation; end-to-end create-and-save test; browser click-through on desktop and phone; tests added to `php-lint.yml`; mobile API doc untouched (no mobile API in this version). | All green; user sign-off. |

### 10.1 Notes carried into Phase 4 (from Phase 3)
- Placement arrives as: stamp_id, pages_mode (this|all|first|last|custom), pages_custom, page_current,
  anchor (tl|tr|bl|br) + dx_mm/dy_mm = the stamp's CENTRE from that corner of the page as SEEN,
  width_mm, rotation_deg (clockwise as seen, -10..10), ink (light|normal|firm), date (Y-m-d or null),
  signature_id (own, or null). Resolve with core/digital_stamp_geom.php (same rules as the screen).
- Pages: use each page's crop box and its /Rotate, so "as seen" matches pdf.js. pdf-lib rotates
  counter-clockwise in PDF space: use -rotation_deg.
- JPG/PNG: one A4 page via dstgImagePage(); apply EXIF orientation first (the browser does).
- Refuse encrypted PDFs (even owner-only) — the screen already does.
- Date text: Courier-Bold, ink colour, 70 % of the date box height, shrunk to 94 % of its width.
- Signature: centred on the stamp, 60 % of its width, not tilted.
- Success reply the screen expects: {reference, title, download_url}.

### 10.2 Phase 4 as built (2026-12-09)
- `core/digital_stamp_engine.php` decides everything; `scripts/stamp_pdf.cjs` only draws. They talk through
  files in a protected work folder (job → info → plan → result), because pipes cannot be waited on with a
  time limit on Windows. Limit 180 s; abandoned work folders removed after 2 hours.
- Reference: `nextCode($pdo, 'STP')` → company prefix, e.g. BTL-STP-0001 (gap-free, inside the transaction).
- Ink variation: a copy of the stamp per document with soft patches, one lighter side and fine grain.
- Photos: EXIF orientation read without the exif extension; the original photo is kept as uploaded.
- `BMS_NODE_BIN` (env or constant) points at Node; the value `none` switches stamping off.
- Placement checked independently in tests: pdf.js reads the stamped PDF back
  (`tests/helpers/inspect_stamped.cjs`) — same numbers as the screen to 0.01 mm on 8 page shapes.
- For Phase 5: the admins' notice links to `digital_stamp?tab=history` — the page must open that tab.

### 10.3 Phase 5 as built (2026-12-09)
- History: `api/stamp/history.php` (server-side DataTable; filters period / stamp / person; search by
  reference, document, stamp or person), `assets/js/digital_stamp_history.js`. Own records with the
  Digital Stamp view right; everyone's with the Library view right. Phone: cards from bms-mobile-cards.js
  with `data-actions-dropdown` (whole gear menu kept); its extra search box is hidden (ours searches all).
- Details window: every stamp placed (page, stamp, size, tilt, ink, date, signature) and both fingerprints.
- Check a copy (`digital_stamp_verify`, used together with the Digital Stamp view right — the page itself
  needs that right): only the SHA-256 of the file is used, the file is never kept. Results: exact stamped
  copy / the original before stamping / different. Checked against one record: only records the user may
  see. Searching all records: details shown only when the file matches; download only with history rights.
  Every check is logged.
- `?tab=history` opens the history tab (the admins' notice links there).

### 10.4 Phase 6 as built (2026-12-09)
- Security sweep: every API action checks rights; downloads and details only for records the user may see;
  storage folders write their own deny-all guard; preview files are tied to the session.
- PHP 8.5: `imagedestroy()` removed (deprecated; broke JSON replies when warnings are shown).
- Server needs: Node.js (any recent LTS) reachable as `node` on PATH, `/usr/bin/node`, or `BMS_NODE_BIN`;
  `proc_open` enabled. Without them the page explains it and nothing is saved.
- CI: `tests/test_digital_stamp_geom_cli.php` runs in php-lint.yml (the other suites need a database).

## 11. Test checklist (no gaps)

- Rights: admin; staff with right; staff without; staff with right but stamp
  limited to others; manager vs non-manager resize; E-Signature closed by
  superadmin → page, APIs and direct URLs all refused.
- Isolation: company A cannot use, see or download company B's stamp or files.
- Raw stamp image: direct URL → 403; preview only ever served.
- Files: PDF 1.4 / 1.7 / compressed xref; scanned; Word export; landscape;
  mixed sizes; rotated pages; 300 pages; 25 MB limit; encrypted; fake PDF
  (renamed .exe); JPG/PNG to PDF; phone photo with EXIF rotation.
- Placement: each of the 9 positions on A4, A3, Letter, landscape; custom page
  list parsing (`1,3,5-7`, spaces, out of range, duplicates); several stamps;
  date only when a date area exists.
- Output: stamp cannot be selected/removed in a PDF reader; prints at true
  size (measure 40 mm on paper); original unchanged byte-for-byte.
- Failure: disk full / engine error → no half-saved record, no orphan files.
- Translation: every new string in `lang/sw.php`; nothing translated is saved
  to the database.
- Phone: 390 px, touch drag, bottom sheet, sticky action bar; desktop 1366 px.

## 12. Out of scope (this version)

- Stamping inside invoices, quotations or other BMS documents (D3).
- Word/Excel input (save as PDF first).
- Mobile app (Flutter) API — can follow later.
- Certified digital signatures (PKI) or a legal guarantee of acceptance.
- Approval workflow (D2).

## 13. Answers (2026-12-08)

1. **Notify admins** each time a non-admin stamps a document — **yes**, in-app via the
   existing notification engine (`core/notify.php` `dispatchEvent`), with a
   notification rule so admins can adjust it.
2. **Limits** 25 MB and 300 pages per document — **yes**.
3. **Check a copy** — its own right `digital_stamp_verify`, **admins by default**,
   grantable in Roles.
