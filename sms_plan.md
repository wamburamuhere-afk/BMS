# SMS plan: platform SMS for BMS companies (Smart POS retail, Smart POS restaurant, Smart BMS)

**Version:** 1
**Date:** 2026-12-09
**Status:** agreed with the owner 2026-12-09 (decisions B1-B12 below). Built phase by phase on branch
`feat/platform-sms` (worktree `bms-sms`, off `develop`). Each phase is tested and committed locally; **one push and
one PR into `develop` after every phase is done** (owner, 2026-12-09).
**Source:** the LMS plan `lms/docs/sms_plan.md` v2 (phases 0-7 built and merged in LMS). This file says what BMS
keeps from it unchanged (section A) and what BMS does differently because of its own architecture (section B).
Rule above all, as in LMS: **no SMS leaves until the super admin allows it.**

---

## A. Kept exactly as in LMS

| # | Rule |
|---|---|
| A1 | **One NextSMS account, one token**, shared with LMS and Vikundi. Companies never see or enter a token (LMS D3). |
| A2 | **Off for every company by default.** The super admin switches SMS on per company and gives it SMS (LMS D4). |
| A3 | A company that runs out **requests more** inside BMS; the super admin approves (LMS D5). |
| A4 | Platform notices to company owners are paid from **our reserve**, never from the company's SMS (LMS D7). |
| A5 | **Nothing is sent by SMS until allowed**: every event, every platform notice and the reserve fallback start off. E-mail and in-app notices keep working as today (LMS D8). |
| A6 | **No loss:** no balance below zero (company, reserve), no price below cost + margin, nothing given beyond what NextSMS holds (LMS D9, section 5.1). |
| A7 | **Sender name:** the company's own approved name; until then `BJP TECH` and every message starts with "CompanyName: " (counted and charged) (LMS D10). |
| A8 | Price **TSh 15 per part** (cost 11), against payment with a reference; free only with a note; SMS do not expire (LMS O1, O2, O5). |
| A9 | Token in a **server file** `/etc/bms/sms.php` (override `BMS_SMS_CONFIG`), never in git, a database, a backup, a log or a page. Only the exact word `live` sends for real; anything else uses NextSMS's test addresses. Demo stays `test` for good. A 401 stops all sending until the token in the file changes. |
| A10 | Ledger in the **control database** (`sms_accounts`, `sms_ledger` append-only, `sms_messages`): a company cannot edit it and restoring an old company backup cannot give used SMS back. |
| A11 | **Hold → charge → release** under a row lock; NextSMS's own `smsCount` is what is charged; a retry never charges twice; a send with no clear answer keeps its hold and is settled later by a lookup, never resent blindly. |
| A12 | A batch that does not fit is **refused whole**, saying what is missing. |
| A13 | **Never read the NextSMS report inbox** (Vikundi empties it). Ask per message by id. References `BMS.<PREFIX>.<company>.<message>` (capitals and dots; LMS and Vikundi ignore it). |
| A14 | Daily **reconciliation** with the NextSMS balance; **free-stock guard**; low-balance alert; `scripts/sms_check.php` test command. |
| A15 | Login codes / temporary passwords stored **masked** once sent; never written to live logs. |
| A16 | **Opt-out** honoured everywhere except essential messages the customer asked for; reminders never go to opted-out customers (LMS O4). |
| A17 | Bulk / marketing only **08:00-20:00** East Africa Time; per-company **daily ceiling**; reserve **monthly cap** (0 = nothing sent). |
| A18 | Super admin SMS menu: **Overview, Companies, Requests, Notices, Messages, Reports, Settings**. Super admin sees masked numbers and never message texts. |

## B. Different in BMS (because of its architecture)

| # | LMS | BMS | Why |
|---|---|---|---|
| B1 | Separate `sms_events.php` engine | Staff alerts: **SMS becomes a channel of `core/notify.php`** (`notification_rules.channel_sms`, the slot already reserved at notify.php "WhatsApp/SMS land here later"). Customer messages: a small event table in `core/sms_events.php` (customers are not users, so `dispatchEvent` cannot reach them) | One staff-alert engine, not two |
| B2 | Super admin gives SMS by hand | **SMS bundles sold on BJP's own invoices**: a BJP product marked as an *SMS bundle* (parts per unit). When the invoice is **fully paid**, `core/vendor_bridge.php` gives `qty × parts` to the linked company automatically, once per invoice. A voided payment raises an alert (never an automatic take-back). Giving by hand stays as a backup | BMS already sells subscriptions this way; the money lands in BJP's own books |
| B3 | Loan events | **Events per product** (section C) | Different businesses |
| B4 | Bulk by loan status | Bulk by **who owes** (credit sales / overdue invoices, min-max days), **bought in the last N days**, **shop**, **customer group**, **hand-picked** | Same "preview = charged" rule |
| B5 | Branch scope | **Shop (warehouse) scope**: each message records its shop; staff only reach customers of their own shops (`scopeFilterSql('warehouse')`); usage is reported per shop. One balance per company | BMS is multi-shop |
| B6 | One company page | **Two looks**: Smart POS (`bms_shop`) gets a simple *SMS* page in the POS menu; Smart BMS (`bms_full`) gets *Communication → SMS*. **The Smart POS till is not changed** (receipt by SMS is sent from the sale record, not a new till button) | Smart POS stays simple and locked |
| B7 | Plan feature `sms` + switch | **Only the super admin switch** `sms_accounts.enabled`. Not added to `SMART_POS_MODULES` or the module list | A fixed module set would switch it on for everyone |
| B8 | Per-company worker fix | Same gap in BMS (crons only reach the main DB). **`BMS_TENANT_ID=<id>` in a CLI run resolves that company**; `cron/sms_worker.php` runs itself once per active/trial company | One crontab line serves every company |
| B9 | EN/SW templates | Templates EN + SW; **Smart POS companies default to Swahili**; the customer-facing language is a company setting | Matches the Swahili rollout |
| B10 | — | **Mobile API**: balance, send a sale receipt / credit reminder by SMS; republish the API doc after merge | The Flutter POS is used daily |
| B11 | Old gateway settings hidden | The **fake SMS tab** in System Settings (Twilio/Infobip simulator) and `api/test_sms_config.php` simulation are removed | They never sent anything |
| B12 | Vikundi share | Free stock subtracts **`sms_other_systems_share`** (LMS + Vikundi), set by the super admin, until BJP SMS joins the wallets | Three systems, one NextSMS balance |

## C. Events (all OFF until the company switches them on; the company must also be enabled)

| Event key | Who gets it | Products | Paid by |
|---|---|---|---|
| `sale_receipt` | Customer (sent by staff from the sale record) | Retail, Restaurant, BMS | Company (manual) |
| `credit_sale` | Customer: a credit (Mkopo) sale was recorded, amount and balance | Retail, Restaurant, BMS | Company (automatic) |
| `credit_reminder` | Customer: credit still unpaid N days after sale (company sets N), once per step | Retail, Restaurant, BMS | Company (automatic) |
| `payment_received` | Customer: a payment on credit / an invoice was recorded | Retail, Restaurant, BMS | Company (automatic) |
| `invoice_issued` | Customer: invoice number, amount, due date | BMS | Company (automatic) |
| `invoice_overdue` | Customer: invoice past due, once per step | BMS | Company (automatic) |
| `online_order_accepted` / `online_order_ready` | Customer of the online shop / menu | Retail, Restaurant | Company (automatic) |
| Staff alerts (`notify.php` rules with SMS on) | Staff with a phone | All | Company (automatic, event `notif:<event_key>`) |
| Platform notices (section F) | Company owner | All | Reserve |

## D. Data

**Control database** (`scripts/setup_control_db.php`, InnoDB, idempotent):
`sms_accounts`, `sms_ledger`, `sms_messages`, `sms_notices`, `sms_reconciliations` (same shape as LMS, plus
`sms_messages.warehouse_id`), `sms_requests` (top-up / sender-name requests: BMS's `feature_upgrade_requests` is keyed
by module and cannot carry a quantity, so SMS requests get their own small table).

**Company database** (`migrations/tenant/` + main `migrations/`):
`sms_outbox` (the company's SMS queue and log: recipient, body, status, attempts, next_attempt_at, segments, cost,
provider id, context_type, context_id, warehouse_id, customer_id, created_by, error), `customers.sms_opt_out`, `notification_rules.channel_sms`. Event switches and
the reminder days are `system_settings` keys (`sms_event_<key>`, `sms_credit_reminder_days`, `sms_lang`).
*Changed in phase 5:* the company's event texts are `system_settings` keys `sms_tpl_<event>_<en|sw>` (defaults and
the event catalogue in `core/sms_events.php`), not new `sms_templates` columns; the legacy `sms_templates` table is left alone.

## E. Phases

| Phase | Work | Done when |
|---|---|---|
| **0. Foundations** | CLI `BMS_TENANT_ID` resolution; `sms_outbox` (tenant + main migrations); `core/sms.php` (segments GSM-7/UCS-2, TZ number format, queue, masking, stale release/cancel); `cron/sms_worker.php` once per company | Tests: masking, segment counts, number format, a company's queued SMS is claimed by its own child run, stale rows cancelled |
| **1. NextSMS v2 + server file** | `core/sms_platform.php` (Bearer, per-number status, plain reasons, 401 stop, test mode, balance); `includes/sms.example.php`; `scripts/sms_check.php`; local NextSMS stub for tests | Stub tests pass; a test-mode send passes on demo |
| **2. Wallet** | Control tables; `core/sms_wallet.php` (give, reverse, provider top-up, hold/charge/release, all guards of A6/A17, free stock with B12); every send goes through it | Two sends at once never go below zero; a retry charges once; nothing sends with every switch off |
| **3. Super admin SMS menu** | `app/superadmin/sms.php` (Overview, Companies, Requests, Messages, Settings) + nav + alerts | Give / reverse / approve work end to end with history |
| **4. BJP invoice bundles** | SMS bundle flag on BJP products; `vendor_bridge` gives SMS on full payment, once; void → alert | Paid invoice → SMS given exactly once; partly paid → nothing |
| **5. Company SMS pages** | Smart POS page + Smart BMS page (dashboard, request more, sender name, event switches + EN/SW templates, single send, opt-out); remove fake SMS tab | A company sees its balance, requests SMS, the request reaches the super admin |
| **6. Events** | Section C hooks (credit sale, reminder, payment, invoice, online orders, receipt from sale record); `notify.php` SMS channel | Each switched-on event sends once and is charged; switched off sends nothing |
| **7. Platform notices** | Owner notices from the reserve (approved, subscription ending 1/0 days, payment recorded, SMS low/received/request decided), all off by default | All off → no SMS; on → once per step, stops at the cap |
| **8. Delivery + reconciliation** | `cron/sms_status.php` (by message id, 48 h), settle unknown holds by reference, daily reconciliation, free-stock alert | Delivered/failed shown; a planted gap raises an alert |
| **9. Bulk** | Audience B4 with shop scope, exact preview, sending hours, campaign link | Preview cost = charged cost |
| **10. Mobile API** | `api/mobile` balance + send receipt / reminder endpoints; API doc update | Endpoint tests pass; doc republished after merge |
| **End** | Full end-to-end create/save test, changelog, push once, PR into `develop` | — |

**Server steps (owner, commands supplied at the end):** create `/etc/bms/sms.php` (mode `test` on demo); add the
every-minute `cron/sms_worker.php` and 5-minute `cron/sms_status.php`; deploy runs the migrations.

## F. Platform notices (reserve, all off by default)

| Event | SMS default |
|---|---|
| Company approved | off (suggest on) |
| Subscription ending 7/3/1/0 days | off (suggest 1 and 0) |
| Access stopped | off |
| Payment recorded (`tenant_payments`) | off |
| SMS received / low / request decided | off |
| Password reset, invites | never |
