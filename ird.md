# IRD Compliance - Remaining Work

Gap list for making Day Khata (multi-tenant) comply with Nepal's IRD electronic billing procedure
(विद्युतीय बिजक सम्बन्धी कार्यविधि, २०७४, चौथो संशोधन). Written 2026-12-12.

**Method.** The IRD-approved reference app (`D:\Projects\zylux\web.hisabkitabnepal.com`) keeps a 22-item
ledger at `ird/ird-compliant.md`. Six read-only audit agents compared that ledger with this codebase,
one slice each. Numbering (#1-#22) follows the reference ledger.

**Verification status.** The first draft of this plan was re-checked on 2026-12-12 by seven independent read-only verifiers (target code, reference code, project rules, IRD requirement coverage). Corrections, new tasks and the decisions they raise are in **section 16**, which takes precedence over earlier sections where they differ.

**Confidence.** This is an audit by reading and grepping code. Nothing was run, no test was executed, and
production infrastructure was not inspected. Each section ends with what was *not* verified. Treat
"✅" as "found in code", not "tested".

Legend: ✅ in place · ⚠️ partial · ❌ missing · - administrative / not a code concern

**Conventions for all tasks below.** Sizes: S (hours), M (about a day), L (multi-day). Money fields use
`App\Support\Money` / `Quantity` with decimal strings, never floats (AGENTS.md C1-C3). Migrations are
additive, in `database/migrations/tenant/`, with a working `down()`. New routes need a `can:` permission
from `config/permissions.php`. Reference paths are relative to the reference app root.

---

## 1. Status at a glance

| # | Requirement | Status | Biggest remaining gap |
|---|---|---|---|
| 1 | Software registration filing | - | Paperwork (section 12; see also #19) |
| 2 | Invoice storage integrity | ⚠️ | `Sale::amend()` edits issued invoices in place and hard-deletes lines |
| 3 | Unique invoice numbers + Schedule 5 | ⚠️ | Numbering done; no Schedule 5 master-bill report |
| 4 | Audit trail | ⚠️ | No old values, no IP/user-agent, many models unlogged |
| 5 | Controlled invoice editing | ❌ | No finalize lock, no correction flow, no direct cancel, no IRD settings |
| 6 | Cancellation with reason | ⚠️ | No `cancellation_type`, no CANCELLED watermark, weak reason rule |
| 7 | Duplicate / reprint marking | ✅ | Per-invoice print history, IP/method, report export |
| 8 | Proper DBMS | ✅ | - |
| 9 | Database backup | ⚠️ | No retention, no off-site copy, no restore procedure |
| 10 | Reports in Excel / XML / PDF | ❌ | No XML anywhere; no PDF for the IRD tax reports (books, registers, VAT summary, TDS) |
| 11 | Access control | ✅ | - |
| 12 | User manual / in-app help | ❌ | Nothing exists |
| 13 | CBMS / IRD integration | ❌ | Nothing exists (`todo/DEFERRED.md` lists it as deferred) |
| 14 | Electronic payment + 10% VAT refund | ⏸ deferred | Out of scope by decision (2026-12-12); tasks T-P1/T-P2 parked |
| 15,16,17,19 | Operational / documentation | - | - |
| 18 | Multi-tenant separation | ✅ | Doc-only caveats |
| 20 | SSL / server security | ⚠️ | No HSTS, no HTTPS forcing, no secure-cookie setting |
| 21 | Schedule 6 formats | ⚠️ | Book PDFs, export-sales column |
| 22 | Printable audit-trail report | ❌ | Viewer only: no diff, no print/export |

---

## 2. Decisions needed before building

Several tasks are blocked on a product or legal choice. Settling these first avoids rework.

| ID | Decision | Why it matters | Recommendation |
|---|---|---|---|
| D1 | **Is there an IRD-mode flag per tenant?** | Gates the edit lock, direct cancel, CBMS and print rules. Without it, locking edits changes behaviour for every tenant. | Yes. Add a tenant-DB setting (see T-A1). |
| D2 | **When is a sale "finalized"?** | Drives the edit lock. Options: first print, or posting. | First print (reference behaviour). Breaks the existing amend flow and its tests for printed bills. |
| D3 | **Fate of `Sale::amend()`** | It rewrites an issued invoice under the same number. | Allow only for unprinted bills; for printed bills use credit note + replacement invoice. |
| D4 | **Unlinked sales returns** (`is_unlinked`) | IRD credit notes must reference the original invoice. | Disallow for IRD-mode tenants. |
| D5 | **Export sales** | Target has no export or zero-rated concept, so CBMS `export_sales` would always be 0 (under-reporting). | Add an order-level `is_export` flag. Needs product sign-off; touches totals. |
| D6 | **Where CBMS credentials live** | Tenant DB (backups carry the secret) vs central DB (cross-database job). | Tenant DB, encrypted cast, SuperAdmin-only edit. |
| D7 | **Cancelling a sale already sent to IRD** | IRD has no cancel API; a sent bill needs a `billreturn` credit note. | Gate `Sale::cancel()` for sent/printed bills onto the credit-note path. |
| D8 | **Master data deletion** (Item, Customer, Account, Brand, Store ...) | Hard deletes conflict with 6(ख)/6(ट). No SoftDeletes anywhere. | At minimum log old values on delete; consider soft deletes for referenced masters. |
| D9 | **Schedule 5: live query vs stored table** | Reference uses a stored `master_bills` table. | Live query over `sales` + `sales_returns` first; add a table only if performance demands. |
| D10 | **Report PDFs: all reports or only IRD-listed ones** | Scopes #10. | IRD-listed only: sales/purchase books, return registers, VAT summary, TDS. |
| D11 | **Do per-line VAT rates exist?** | Per-rate invoice breakdown only matters then. | Mark per-rate breakdown not applicable unless planned. |
| D12 | **Nepali-script amount in words** | Currently English with Indian grouping. | Confirm with IRD / accountant whether Devanagari is required. |
| D13 | **Backup retention and off-site target** | Needs a retention period and a storage owner. | Operator decision. |

---

## 3. Build order

Superseded by the phased plan in **section 15**. E-payment (#14) is out of scope.

---

## 4. #2, #3 - Invoice integrity, numbering, Schedule 5

**Status.** Ledger layer is strong; document layer is weak.

**In place**
- Posted vouchers/lines are immutable (`app/Models/JournalVoucher.php:48-54`, `JournalVoucherLine.php:30`); corrections use `JournalVoucher::reverse()`.
- No destroy route for sales, sales returns or purchases.
- `Sale::cancel()` is a status change with reason, user, time and reversal voucher; the row is kept.
- Buyer name/PAN/address snapshotted at posting.
- Numbering: per-fiscal-year, row-locked (`VoucherSequence::claimNext`), unique on `(fiscal_year_id, invoice_number)`; credit-note and capital-sale numbering likewise. Cancelling leaves no holes.

**Gaps and tasks**

| ID | Task | Size | Notes |
|---|---|---|---|
| T-A2 | Finalize lock on sales: add `Sale::isFinalized()` (a `PrintLog` row exists, or IRD-issued); add a blocker to `Sale::editBlockers()` and re-check under lock in `amend()`; hide Edit via the `can_edit` hint. | S-M | Mirror `Order::isFinalized/canBeEdited` and `CapabilityMap` in the reference. Existing amend tests need updating (D2/D3). |
| T-A5 | Keep original lines on amend. `retireForAmendment()` (`Sale.php:865-885`) hard-deletes `sale_lines` and stock movements; only an ActivityLog snapshot remains. Soft-supersede lines (`superseded_at`/`amendment_no`) or write an append-only JSON revision table. | L | High blast radius if line queries must scope on non-superseded. The append-only snapshot table is the cheaper option. Not needed if D3 removes amend for issued bills. |
| T-C1 | Model-level immutability: `deleting` guards on `Sale`, `SaleLine`, `SalesReturn`, `PrintLog`; `updating` guard on `PrintLog`. | S | No guards exist today. |
| T-F1 | **Schedule 5 report** (master bill, 6(ङ)): query over `sales` + `sales_returns`, with Excel, PDF and XML export. Fields: Sync with IRD, IS_Bill_Printed, Printed_Time, Printed_by, Is_realtime, VAT_Refund_Amount, Transaction Id, Entered_By, Payment_Method and the rest of the 20. | M-L | Mirror `Api/ReportController` `schedule5*` methods, `Exports/Schedule5Export.php` and the `schedule5` Vue views. Print time/printed-by come from `print_logs`; Entered_By from `created_by`; Payment_Method from `payment_mode`. Sync/realtime fields depend on CBMS (section 7). See D9. |
| T-F2 | Optional duplicate/gap checker for invoice sequences. | S | `app/Support/Branches/Audit/NumberingChecks.php` may already cover it; read it first. |

**Numbering (verified).** Full, abbreviated and PAN invoices each run their own series (the reference also splits by order type). Per-branch numbering is an opt-in per fiscal year (`fiscal_years.numbering_scope`, default `shared`). In per-branch scope the printed number is `{prefix}-{series_code}-{n}`, so the `(fiscal_year_id, invoice_number)` unique index still holds and CBMS never sees a duplicate. The remaining risk is regulatory: 6(ङ) asks for sequential numbering per fiscal year, and the reference found per-warehouse counters a real problem. See D14 / T-N1 in section 16.

**Not verified.** `SalesReturn` / `PurchaseReturn` / `CapitalSale` posting code, purchase numbering relevance, and whether `company_settings` already has a usable IRD flag.

---

## 5. #5, #6 - Controlled editing, corrections, cancellation

**Status.** Sales returns already work as credit notes and cancel requires a reason. The IRD control layer around them is missing, and today the app allows the opposite of what IRD wants (in-place amend of posted sales).

| ID | Task | Size | Notes |
|---|---|---|---|
| T-A1 | **Per-company IRD settings** in the tenant DB: `ird_registered_billing`, `direct_cancel_enabled`, `cancel_flow_enabled`, `correction_flow_enabled`, `cbms_sync_mode`, plus a resolver (reference: `IrdBilling`, `UpdateIrdBillingSettingsAction`). SuperAdmin-only edit via `TenantCompanySettingController`. | M | Prerequisite for most of this section and for CBMS. See D1. |
| T-A3 | Migration for correction links: `corrected_sale_id` / `replaces_sale_id` on `sales`; `credit_note_kind` (`correction`\|`cancellation`) on `sales_returns`. | S | |
| T-A4 | `SalesCorrectionService`: full-value credit note through the existing `SalesReturn` posting, then a replacement `Sale::post()` dated today with a new number; `POST sales/{sale}/correct` with new permission `sales.correct`. | M-L | Mirror `SalesCreditNoteService::issueCreditNote` and `SalesController::correctSalesWithCreditNote`. Money-sensitive. Must handle named-customer vs walk-in refunds, closed fiscal year, current-BS-month rule, and prior partial returns (cap to remainder). |
| T-A6 | Make `sale_id` mandatory on sales credit notes: disable or restrict `storeUnlinked`. | S | See D4. |
| T-A7 | Edit chooser modal ("Change content" vs "Cancel") in `Sales/Index.vue`. | M | Mirror `EditOrderChooserModal.vue`. |
| T-A8 | Direct Cancel eligibility service: same BS day, no print log, CBMS log absent or pending, no return, period open; otherwise fall back to credit-note cancel. Plus a cancel-preview endpoint and cancel modal UX. | M | Mirror `SalesDirectCancelEligibility`. Without CBMS, "pre-sync" reduces to "unprinted and same day"; confirm scope. |
| T-A9 | Gate existing `Sale::cancel()` so finalized/printed/sent sales must use the credit-note path. | S | See D7. |
| T-B1 | Migration: `sales.cancellation_type` (string, not enum). Set in `Sale::cancel()` and the direct path. | S | The reference hit an ENUM-truncation bug here; use a string. |
| T-B2 | CANCELLED diagonal watermark with cancel date and reason on the three IRD PDFs (`pdf/ird/{tax,abbreviated,pan}.blade.php`), `sale-receipt.blade.php` and the POS receipt. | S-M | Today only a badge exists (`_styles.blade.php:33`). Do not watermark credit-noted originals; they stay live. |
| T-B3 | Raise cancel-reason minimum to 10 characters in `SaleController::cancel` and `Sale::cancel`. | S | |
| T-B4 | **Corrected-invoices report**: original and replacement numbers, credit note, reason, actor, date, totals; include amend history if amend stays. Excel + PDF. New permission `corrected_invoices.view`. | M | Build from the `CancelledDocumentsExport` pattern; mirror `CorrectedOrdersReportService`. |

**Already satisfied for #6:** mandatory reason, reversal voucher in the Reversal series, `sales.cancel` permission, cancelled sales listed at `/sales/cancelled` and in Cancelled Documents, and no receipts allowed against a cancelled sale (`Receipt.php:361`).

**Not verified.** POS sale path and whether it also calls `Sale::amend`; whether `SalesReturn` can issue a full-value return after a partial one; purchase and purchase-return edit/cancel parity; whether any flag already marks the "Original" print; the permission seeding path for new keys.

---

## 6. #4, #22 - Audit trail and audit report

**Status.** `activity_logs` (tenant DB, append-only by convention) is written by `app/Observers/ActivityLogObserver.php`, with observers attached in `AppServiceProvider` plus 12 hand-written `ActivityLog::create` call sites (verified; observers cover 28 models, Item and Customer on create only). The page (`ActivityLogController@index`, `Tenant/Admin/ActivityLog/Index.vue`) has subject-type and date filters only.

| ID | Task | Size | Notes |
|---|---|---|---|
| T-L1 | **Capture old and new values.** Add `old_values`/`new_values` JSON (or reshape `changes` to `{field:{old,new}}`, keeping old rows readable). Observer must use `getOriginal()` on update and a full redacted snapshot on create/delete. Today `created`/`deleted` rows store nothing and updates store only new values. | M | Highest priority. Existing rows cannot be backfilled; document that. Item logging must keep redacting `purchase_rate` (see the comment at `AppServiceProvider.php:95-100`: an Item update row would show another branch's purchase rate). Watch row size. |
| T-L2 | Add `ip_address`, `user_agent` and a `source` label (`http`, `console:<command>`, `queue:<job>`). Consolidate the hand-written call sites behind one `ActivityLog::record()` helper. | S | Console/queue rows currently show null user with no context. |
| T-L3 | Extend coverage. No log today for: Supplier create/update, Item update, Customer update, CompanySetting (IRD/VAT settings, active invoice type, PAN), Branch, Store, Brand, ItemCategory/Subcategory/Variety/Unit, Project, Agent, Notice, VoucherSequence, PrintLog, Backup. Keep `subjectTypeOptions()` in sync. | M | Reference list: `flags/ird-activity-log-coverage-gaps.md` (25 models). |
| T-L4 | Immutability: `updating`/`deleting` throw on `ActivityLog`; keep a user-name snapshot because `user_id` is `nullOnDelete`; consider a DB-level REVOKE or trigger. | S-M | See D8 for master-data deletes. |
| T-L5 | Diff view: expandable row or drawer showing field old to new. | S-M | Mirror `ActivityLogView.vue`, `ActivityLogFieldLabels`, `ActivityLogPresenter`. |
| T-L6 | **Print / PDF / Excel / CSV export** of the log with diffs: `print`, `pdf`, `csv`, `xlsx` actions, `ActivityLogExport`, `pdf/activity-log.blade.php` (landscape, `field: old → new`), user filter, CSV-injection-safe, row cap (reference caps PDF at 2000), branch-visibility filter, routes in `routes/tenant-activity-log.php`. | M-L | Mirror `ActivityLogReportExportAction`, `ActivityLogReportPdfAction`, `pdf_activity_log_report.blade.php`, `ActivityLogDiffExportTest`. Reuse `pdf.layout`. |

**Not verified.** Behaviour of the 12 manual call sites, `ActivityLogTest` coverage, whether Item/Customer/Supplier updates are logged elsewhere, whether CBMS credentials will need their own audit rows (they do once built), BS dates in exports, DB grants.

---

## 7. #13 - CBMS / IRD integration

**Status.** Nothing exists. Reusable building blocks: `Sale.buyer_pan`, `Sale` amount fields, `SalesReturn.credit_note_number` / `sale_id`, `CompanySetting.pan_vat_number` (seller PAN, already platform-admin edited), `NepaliCalendar::adToBs`/`formatBs`, `encrypted` casts, `QUEUE_CONNECTION=database`, and the Kathmandu-timezone scheduler in `routes/console.php`. Put code in `app/Support/Cbms/` (there is no `app/Services`).

**Reference behaviour to replicate (live-verified in the reference on 2026-09-03; endpoint behaviour not re-checked)**
- `POST https://cbapi.ird.gov.np/api/bill` (21 JSON fields) and `/api/billreturn` (adds `ref_invoice_number`, `credit_note_number`, `credit_note_date`, `reason_for_return`).
- Response is a bare integer: 200 success, 100 credentials mismatch; `/bill` 101 = already exists; `/billreturn` 101 and 105 = bill missing; 102-104 failures. 101/105 go to `needs_review`.
- Traps found only by live calls: `datetimeClient` must be ISO with `T`; `invoice_date`, `credit_note_date` and `fiscal_year` must be **BS** strings (AD returns 104).
- IRD test login: `Test_CBMS` / `test@321`, PAN `999999999`.
- Claim/lock: `syncing` status with `claimed_at` + `claim_token`; stale claims (over 30 min) become `failed` and are never auto-retried; unique index per document.
- Hourly scheduled run sends only `billreturn` logs, so a credit note never precedes its source bill.
- Nightly mode creates a `pending` log; `cbms:sync-nightly` sends everything dated before today at 00:05 Kathmandu.

**Tasks, in dependency order**

| ID | Task | Size |
|---|---|---|
| T-C2 | Config and contract: `cbms` block in `config/services.php` (mode, base_url, timeout) and `.env.example`; `CbmsClientContract`, `SimulationCbmsClient`, binding in `AppServiceProvider`. Decide whether Simulation stays in prod. | S |
| T-C3 | Credentials and sync-mode storage: tenant migration for `cbms_username`, `cbms_password` (encrypted), `cbms_enabled`, `cbms_sync_mode`; SuperAdmin-only form in `TenantCompanySettingController` and a Central Vue page; password write-only with a `has_password` flag; audited (T-L3). See D6. | S-M |
| T-C4 | `cbms_invoice_logs` migration and model: `document_type` (bill/billreturn), FKs to `sales` and `sales_returns`, snapshot fields (buyer PAN/name, seller PAN, taxable, VAT, export, exempt, `ref_invoice_number` varchar 64), credit-note fields, status (pending/syncing/sent/failed/needs_review/skipped), claim fields, request/response payloads, attempts, error; unique per document. | M |
| T-C5 | `LiveHttpCbmsClient` (`send`, `sendReturn`, defensive parsing, separate code maps). Mirror `LiveHttpCbmsClient` and its test. | M |
| T-C6 | **`CbmsInvoiceService`** (hardest): `queueInvoice`, `queueBillReturn`, `buildPayload`, `claimForSend`, `send`. See open points below. | L |
| T-C7 | Hooks: queue on sale / return finalize via a queued job so a failed send never blocks the sale transaction; restore tenant context inside the job. Mirror `SubmitOrderToCbmsJob`. | M |
| T-C8 | Commands and schedule: `cbms:queue-pending`, `cbms:send-pending`, `cbms:retry-failed`, `cbms:sync-nightly`, each looping tenants (follow `RunDailyBackups`). Hourly with `withoutOverlapping`; nightly 00:05 Kathmandu. | M |
| T-C9 | UI: per-company log list, detail, retry and needs-review resolution (likely Central), read-only sync status and badges on sales list/show. Mirror `CbmsLogs*.vue`, `CbmsInvoiceLogController`, `CbmsLogResolution`. | M |

**Open points for T-C6**
- `export_sales`: no source exists (D5). Sending 0 under-reports exports.
- `tax_exempted_sales` can map from `Sale.nontaxable_amount`; for PAN invoices (`force_non_taxable`) the whole amount lands there.
- Seller PAN empty: park as `needs_review`, do not send.
- Buyer PAN for cash sales: check what the reference does.
- `fiscal_year` derived from the BS date (Shrawan-Ashadh); `invoice_number` is the printed series number; amounts as exact decimals.
- Which documents are sendable: sales, abbreviated, PAN, and possibly `capital_sales` (separate table; confirm).
- Returns: linked return references `sale.invoice_number`; unlinked returns go to `needs_review` (or are disallowed, D4); pending/rejected returns must not be sent until approved.
- Cancel and amend of a sent bill need a `billreturn` path (D7).

**Not verified.** The reference service/client/commands were not read line by line; target Sale/SalesReturn flows were not traced end to end; no prior CBMS plan in `plans/` or `todo/` was checked beyond `DEFERRED.md`; `config/tenancy.php` conventions for tenant-aware commands.

---

## 8. #7 - Duplicate / reprint marking

**Status.** Mostly done and stronger than the reference. `print_logs` is append-only (unique `(printable_type, printable_id, copy_number)`, row-locked), `PrintLog::record()` is called on all 14+ print paths, and "Original" / "Copy of Original - N" is stamped on A4, the three IRD formats and the POS receipt. A Print Log report exists.

| ID | Task | Size |
|---|---|---|
| T-D1 | Add `ip_address` and `method` (pdf/pos/email) to `print_logs`; populate inside `PrintLog::record()` via `request()` so the 14 call sites stay untouched. | S |
| T-D2 | Per-invoice **Print History** panel (Original, Copy 1, Copy 2 ... with user and time) on sale, sales-return and receipt detail views. Reference added this as a drawer tab on 2026-09-24. | S |
| T-D3 | Excel / PDF export of the Print Log report with an ascending (chronological) option; verify whether the page already has an export button. | S-M |
| T-D4 | Verify cancelled bills are watermarked on reprint rather than silently reprintable (overlaps T-B2). | S |

---

## 9. #10 - Reports in Excel / XML / PDF

**Status.** Excel is broad (about 45 classes in `app/Exports/`, no CSV path). **No XML exists anywhere.** Report PDFs exist for the accounting reports (ledger, trial balance, income statement, balance sheet, day/cash/bank book) and for debtors, creditors and the aged reports; **none exist for the IRD tax reports** (sales/purchase VAT books, return registers, VAT summary, unified VAT register, TDS, sales/purchase registers, print log). Other PDFs are per-document.

| ID | Task | Size |
|---|---|---|
| T-E1 | Generic XML report response helper (`SimpleXMLElement`), wired as `?format=xml` for sales/purchase VAT books, registers, return registers, VAT summary, unified VAT register. Mirror the reference `ReportController` XML branch. | M |
| T-E2 | Report PDF export for the same set via dompdf (reuse the debtors-PDF pattern). Scope per D10. | M-L |
| T-E3 | Export routes for the reports with none: TDS (`/reports/tds`, index only), Sales Register, Purchase Register. Export format picker in the report Vue pages. Reuse the existing `tax_reports.export` permission. | S each, S-M for UI |
| T-E4 | Schedule 5 export (see T-F1). | in T-F1 |

**Not verified.** Whether the Excel columns match IRD specs; whether every export route carries a `can:*.export` key; whether `sales/abbreviated/export` is anything like Schedule 5; inter-branch balances, print-log and accounting `/{report}` PDF coverage.

---

## 10. #9, #11, #18, #20, #8 - Infrastructure and security

**#8 Proper DBMS ✅.** MySQL per tenant in prod. Optional hardening: the provisioner-vs-runtime DB user split is documented (`deploy/mysql-credentials.md`, `mysql-grants.sql`) but not wired; mem.md marks it deferred.

**#11 Access control ✅.** Granular permission catalog, `owner_only` keys, platform-admin 2FA, login throttling. Optional: confirm every export route has a `can:*.export` gate.

**#18 Tenant separation ✅.** DB per tenant via stancl. Three doc-level follow-ups (S): the `config/tenancy.php` comment saying "zero Storage usage" is stale now that `BackupController` uses `Storage::disk('local')` (paths are tenant-scoped, so safe); confirm which database holds the sessions table and that the cookie does not cross tenant domains; note the shared runtime DB user.

**#9 Backup ⚠️.** Per-tenant mysqldump (`BackupController`), `backups:run-daily` at 20:00 Kathmandu, owner-only (`backups.manage`). Tasks:

| ID | Task | Size |
|---|---|---|
| T-H1 | `backups:prune` command with retention (see D13), scheduled in `routes/console.php`. | S-M |
| T-H2 | Off-site copy to an S3/SFTP disk after `performBackup`; encrypt or use a private bucket (backups hold the full books). | M |
| T-H3 | Failure alerting to the platform admin (today only `report()` and exit code). | S |
| T-H4 | Write the operating procedure (location, retention, manual restore) for the Schedule 7 paperwork; optionally a restore command. | S (S-M for restore) |
| T-H5 | Verify on production: `mysqldump` path and `MYSQLDUMP_PATH`, and that the `schedule:run` cron is installed. | S |

**#20 SSL / security ⚠️.** `SecurityHeaders` middleware (strict CSP, nosniff, Referrer-Policy, `frame-ancestors 'none'`) is in the web group and tested. Tasks:

| ID | Task | Size |
|---|---|---|
| T-S1 | Add HSTS to `SecurityHeaders`, production-only and only when `$request->secure()`. | S |
| T-S2 | HTTP-to-HTTPS enforcement: `ForceHttps` (opt-in via `FORCE_HTTPS_REDIRECT`) and `URL::forceScheme('https')` in `AppServiceProvider::boot` (never `app()->environment()` inside `config/*`; it crashed the reference). **Configure `trustProxies` in `bootstrap/app.php` first** or a reverse proxy causes a redirect loop. | S-M |
| T-S3 | Set `SESSION_SECURE_COOKIE=true` in production; add `APP_ENV=production`, `SESSION_SECURE_COOKIE` and `FORCE_HTTPS_REDIRECT` to `.env.example`; consider `SESSION_ENCRYPT=true`. | S |
| T-S4 | Browser-test the CSP (`script-src 'self'`, no inline/eval); check PDF blob-iframe previews if any. | S |

**Not verified.** Production nginx, TLS and `.env`; session table location; tests were read but not run.

---

## 11. #21 - Schedule 6 formats

**Status.** The three invoice formats (`pdf/ird/{tax,abbreviated,pan}.blade.php`), Original/Copy stamps, amount in words (`AmountInWords`), BS dates with AD and fiscal-year name, credit note (`pdf/sales-return.blade.php`) and debit note (`pdf/purchase-return.blade.php`) exist. Registers exist as on-screen reports with xlsx export.

| ID | Task | Size |
|---|---|---|
| T-V1 | **Sales Book and Purchase Book PDFs** in the Schedule 6 2(क) layout, with firm name / PAN / month-year header; likewise the return registers if wanted. New `pdf/sales-book.blade.php`, `purchase-book.blade.php`; controller actions and routes in `routes/tenant-reports-sales-purchase.php`; PDF buttons in `SalesVatBook.vue` / `PurchaseVatBook.vue`. Mirror `pdf_schedule6_sales_book.blade.php` and `Schedule6Helper`. Decide between the exact 10-column layout and the current wider columns plus a PDF. | M |
| T-V2 | **Export Sales and Discount columns** (both are in the Schedule 6 2(क) book and missing from `SalesVatBookExport` / `UnifiedVatRegisterExport`, which also carry extra Capital and Round Off columns) in books and invoices: tenant migration, `Sale.php`, sale create/POS forms, `saleVatRow`, book exports. Reference uses an order-level `is_export` plus a line-level exempt snapshot. Same decision as D5. | M |
| T-V3 | Per-rate VAT breakdown on the invoice (`sales.vat_rate` is one rate per bill). Not applicable unless per-line VAT is planned (D11). | S-M |
| T-V4 | Verify credit/debit notes carry the Copy stamp and amount in words (inherited from the layout); verify `PrintLog` is written for credit/debit note prints. | S |
| T-V5 | Nepali-script amount in words, if required (D12). | S |

**Not verified.** Rendered PDFs, `SalePrintTest`, `PurchaseVatBook` columns, whether the reference `Schedule6Helper` rules were compared.

---

## 12. #12, #14 and registration paperwork

**#12 User manual / in-app help ❌.** Nothing exists. The reference's own status here is only ⚠️ (it removed its in-app Help Center on 2026-10-30). Karyabidhi 6(ढ) calls for the file to be available in-app, so build it.

| ID | Task | Size |
|---|---|---|
| T-M1 | Printable manual PDF (English is acceptable): `pdf/user-manual.blade.php` plus a download route. Mirror `pdf_user_manual.blade.php`. | M (content is the main cost) |
| T-M2 | Minimal in-app Help page with a nav entry (`nav-items.js`, with a `permission`), controller and route. | M |

**#14 Electronic payment ⏸ DEFERRED (user decision 2026-12-12; not in the phased plan).** `payment_mode` is only `cash|bank|partial|credit`. The reference also leaves transmission unbuilt (no live gateway).

| ID | Task | Size |
|---|---|---|
| T-P1 | Capture optional `payment_instrument` (fonepay, esewa, khalti, connectips, card ...) and `transaction_id` on sales and POS: migration, `Sale.php`, validation, create/POS UI. | S-M |
| T-P2 | Store `vat_refund_amount` (10% of VAT, per Schedule 5 and 6(थ)) as a stored field only. | S |
| - | Transmission to a payment operator: blocked on an NRB format and a live gateway. Document as deferred. | L, blocked |

**Registration paperwork (Schedules 3 and 7) ❌.** The target has no IRD documents registry. The reference plan (`plans/ird-registration-documents.md`) defines five documents: equipment specification, user manual, data integrity, backup and recovery, system architecture; three drafts live in the reference's `ird/registration/*.md`.

| ID | Task | Size |
|---|---|---|
| T-R1 | Port the three drafts and write the equipment specification into `resources/ird-documents/` with a `config/ird_registration.php` for hosting facts. **Re-confirm every hosting fact**: the reference values (Telenet, `web.hisab-kitab.app`, PHP 8.5, Octane) probably do not apply here. | M |
| T-R2 | Registry, PDF layout, controller and Central route with ZIP download. | M |
| T-R3 | Central Vue page with editable applicant fields. | M |
| T-R4 | Schedule 7 (tripartite agreement) data sheet: SSL, DB-per-tenant via stancl, DB and version, URL. | S |
| T-R5 | A "20 sample invoices in Excel" export and the Schedule 5 view (T-F1) as Schedule 3 evidence. | S-M |

Evidence the software already produces for Schedule 3: Copy-of-Original reprints, credit/debit notes, cancelled invoices, print log, activity log.

---

## 13. Out of scope for the code

#1 filing, #15-17 and #19 (operational / documentation items) and the Schedule 7 signing are administrative. They need a human at Zylux, not a code change.

---

## 14. Hand-off notes

- Do not start T-C* (CBMS) before T-A1, D5 and D6 are settled.
- Several tasks touch the same files (`Sale.php`, `SalesReturn.php`, `routes/tenant-*.php`, `config/permissions.php`, `nav-items.js`). Sequence them serially and keep wiring files with the coordinator (AGENTS.md section 3).
- Per project rules, agents write no tests and run no tests; each task needs human-run verification commands prepared at its gate.
- Re-verify the "Not verified" lists above before relying on any ✅.

---

## 15. Phased plan (e-payment excluded)

**Working rules for every phase** (from AGENTS.md, `.ai/rules/general.md` and standing user preferences)
- Chunk work into agent tasks of at most 3 owned files and 2-3 checkboxes; run chunks that touch the same file serially.
- The coordinator alone edits shared wiring: `routes/tenant*.php`, `config/**`, `resources/js/lib/nav-items.js`, `composer.json`, `package.json`. Workers report these as Cross-File Requests.
- Money-touching chunks (credit-note split, export sales, CBMS payload) go to `builder-high`; boilerplate to `scaffolder`; the rest to `builder`.
- Agents write no tests, run no tests, builds or migrations, and never commit. At each gate the coordinator hands the user a file list for the commit and the exact commands to run.
- Review each phase with several parallel, narrow-slice reviewer agents, not one.
- Read the matching `.ai/rules/*.md` files (index at `.ai/rules/index.md`) before editing any path they cover.
- **Phase exit gate:** `php -l` and Pint clean on touched files, zero banned float/rounding calls on money paths, reviewers' findings resolved, user runs the listed tests and confirms.

### Phase 0 - Decisions (no code)

Settle these defaults, or override them, before Phase 1. Defaults are the recommendations from section 2.

| Decision | Default | Needed by |
|---|---|---|
| D1 IRD-mode flag per tenant | Yes, tenant-DB setting | Phase 1 |
| D2 / D3 finalized = first print; amend allowed only for unprinted bills | Yes | Phase 3 |
| D4 unlinked sales returns | Disallowed when IRD mode is on | Phase 3 |
| D5 export sales | Add an order-level `is_export` flag | Phase 4 |
| D6 CBMS credentials | Tenant DB, encrypted, SuperAdmin-only | Phase 5 |
| D7 cancelling a printed or sent bill | Forced onto the credit-note path | Phase 3 |
| D8 master-data deletes | Log old values on delete now; soft-delete decision deferred | Phase 2 |
| D9 Schedule 5 | Live query, no stored table | Phase 4 |
| D10 report PDFs | IRD-listed reports only | Phase 4 |
| D11 / D12 per-rate VAT / Devanagari words | Not applicable / not required, unless the accountant says otherwise | Phase 4 |
| D13 backup retention and off-site target | Operator to choose | Phase 6 |

### Phase 1 - Foundations

Goal: the switches and guards everything else relies on, plus the cheap independent wins.

| Chunk | Tasks | Agent |
|---|---|---|
| 1a | T-A1 IRD settings: tenant migration, resolver, `CompanySetting` / `TenantCompanySettingController` edit, Central Vue form. Split into backend and frontend chunks. | builder |
| 1b | T-C1 immutability guards on `Sale`, `SaleLine`, `SalesReturn`, `PrintLog` | builder |
| 1c | T-D1 print-log `ip_address` / `method` (migration + `PrintLog::record()`) | builder |
| 1d | HTTPS: T-S1 HSTS, T-S2 `ForceHttps` + `forceScheme` + `trustProxies`, T-S3 env/cookie settings. Proxy setup must be confirmed with the operator first. | builder |

Gate: user runs the settings, print and security-header tests and confirms HTTPS behaviour on a staging host. Chunk 1d is independent and can run alongside the others.

### Phase 2 - Audit trail (#4, #22)

Goal: capture before-and-after state before building features that mutate invoices, so every later change is traceable.

Serial order, because they share `ActivityLogObserver` / `ActivityLog`:
1. T-L1 old/new values: migration, observer, model casts. `builder-high` (redaction rules, Item `purchase_rate` invariant).
2. T-L2 IP, user-agent, source label, plus the `ActivityLog::record()` helper and conversion of the manual call sites.
3. T-L4 immutability guards and user-name snapshot.
4. T-L3 coverage extension, in batches of 3-4 models; coordinator updates `AppServiceProvider` and `subjectTypeOptions()`.
5. T-L5 diff drawer, then T-L6 print / PDF / Excel / CSV export (backend, routes, then Vue as separate chunks).

Gate: user runs the existing `ActivityLogTest`, spot-checks a diff and a PDF export. No new tests are written (standing preference).

### Phase 3 - Editing, corrections and cancellation (#5, #6, #7)

Goal: an issued invoice can no longer be silently changed; corrections go through credit note plus replacement.

Depends on: Phase 1 (settings, guards), Phase 2 (audit capture).

| Step | Tasks | Agent |
|---|---|---|
| 3a | T-A2 finalize lock and `editBlockers()` printed rule; T-A9 gate `Sale::cancel()`; T-B3 reason minimum | builder-high |
| 3b | T-B1 `cancellation_type`; T-B2 CANCELLED watermark (separate chunk per template group) | builder |
| 3c | T-A3 correction-link migration; T-A6 restrict unlinked returns | builder |
| 3d | T-A4 `SalesCorrectionService` and `sales.correct` permission (coordinator adds the permission and route) | builder-high |
| 3e | T-A7 edit chooser modal; T-D2 Print History panel | builder |
| 3f | T-A8 direct-cancel eligibility and cancel preview. The "CBMS log absent or pending" condition is left as a stub until Phase 5. | builder-high |
| 3g | T-B4 corrected-invoices report; T-D3 print-log export | builder |
| 3h | T-A5 only if amend stays available for issued bills; otherwise dropped | builder-high |

Gate: reviewers run narrow slices (lock, correction math, cancel, templates). User runs the existing sale, return and print tests and manually walks create, print, correct and cancel. Existing amend tests that assert in-place editing of printed bills will fail by design; the coordinator lists them for the user rather than writing new tests.

### Phase 4 - Export sales, Schedule 5 and report formats (#3, #10, #21)

Depends on: D5, D9, D10 settled; Phase 3 done (corrections feed the registers).

| Step | Tasks | Agent |
|---|---|---|
| 4a | T-V2 export sales (migration, `Sale`, create/POS forms, `saleVatRow`, book exports). Money-critical. | builder-high |
| 4b | T-F1 Schedule 5 report (query, controller, export, PDF, Vue, nav). The sync / real-time columns are present but empty until Phase 5. | builder-high, split into 3 chunks |
| 4c | T-V1 Sales Book and Purchase Book PDFs; return-register PDFs if wanted | builder |
| 4d | T-E1 XML helper, wired per report in batches; T-E2 report PDFs; T-E3 TDS, Sales Register and Purchase Register exports | builder |
| 4e | T-V4 credit/debit note stamp check; T-F2 sequence checker, optional | builder |

Gate: user compares the Schedule 5 and book outputs against the IRD sample layouts, using a few known invoices including a cancelled one, a credit note and an export sale.

### Phase 5 - CBMS integration (#13)

Depends on: Phases 1, 3 and 4; D5 and D6 settled; IRD test credentials available (`Test_CBMS`, PAN `999999999`). Build and verify in simulation mode before touching the live endpoint.

Serial order:
1. T-C2 config and simulation client; T-C3 credentials storage and SuperAdmin form (audited via Phase 2).
2. T-C4 `cbms_invoice_logs` migration and model; T-C5 live HTTP client.
3. T-C6 `CbmsInvoiceService` (payload, claim/lock, send), split into queue, payload and send chunks. `builder-high`. Exact-decimal amounts, BS dates, `needs_review` routing.
4. T-C7 queue hooks and tenant-aware job; T-C8 commands and schedule.
5. T-C9 sync-status UI, retry and needs-review resolution.
6. Wire the Phase 3 direct-cancel stub and the Phase 4 Schedule 5 sync columns to the log.

Gate: user runs the simulation tests, then a live test against the IRD test account: one sale, one credit note, a duplicate (expect 101), a wrong credential (expect 100), and a nightly run. Confirm the live response codes still match the reference notes, which were recorded in September.

### Phase 6 - Operations and documents (#9, #12, #20, paperwork)

Mostly independent of the code phases; can start once Phase 1 is done, in parallel with Phases 3-5.

| Step | Tasks |
|---|---|
| 6a | T-H1 backup prune, T-H3 failure alert, T-H4 backup and restore procedure document; T-H2 off-site copy once D13 is decided; T-H5 production checks (operator) |
| 6b | T-M1 manual PDF, T-M2 in-app Help page (content drafting is the main effort; the user should review the text) |
| 6c | T-R1 to T-R4 registration documents and Schedule 7 data sheet. Hosting facts must come from the operator. |
| 6d | #18 doc follow-ups (stale tenancy comment, sessions table location); T-S4 CSP browser check |

### Phase 7 - Verification and sign-off

1. User runs the full test suite and `npm run build`.
2. Re-run the six-slice audit against the finished code and update the status table in section 1.
3. Produce the Schedule 3 evidence set: 20 sample invoices in Excel (T-R5), Schedule 5 export, print log, activity log, cancelled and corrected reports.
4. Hand off the administrative items (#1 filing, #15-17, #19, Schedule 7 signing).

### Dependency summary

```
P0 decisions
  └─ P1 foundations ──┬─ P2 audit trail ── P3 editing/cancel ── P4 export + Schedule 5 + formats ── P5 CBMS ── P7 sign-off
                      └─ P6 ops + documents (parallel track) ───────────────────────────────────────────────┘
```

Biggest risks: the Phase 3 behaviour change for existing tenants (mitigated by the IRD-mode flag), the money-path work in 3d, 4a and 5, and CBMS endpoint behaviour having drifted since the reference was verified.

---

## 16. Verification results (2026-12-12) - supersedes earlier sections where they differ

Seven verifiers re-checked the plan: sale edit/cancel/print code, audit trail code, reports/exports/permissions, infra and security, reference-app facts, project rules and recorded decisions, and coverage against the IRD requirement text. I personally re-checked two disputed points (XML wording, branch numbering).

### 16.1 Claims confirmed against code
Amend rewrites issued sales in place and hard-deletes lines and stock movements (`Sale.php:524`, `retireForAmendment` 865-888); `editBlockers()` ignores printing; no hard-delete route for Sale/SalesReturn/Purchase; POS only posts through `sales.store` and prints via `GET /sales/{sale}/print` (so a print lock covers POS); `Sale::cancel()` has `max:500` and no minimum; no `cancellation_type`; no diagonal watermark (badge only); full return after partial is allowed up to the remaining quantity; no model-level guards; no IRD/CBMS columns in `company_settings`; audit log stores no old values, IP or source and `Index.vue` never renders `changes`; no XML, no Schedule 5, no manual or help page anywhere; no HSTS, `ForceHttps`, `trustProxies`, secure-cookie setting; no backup prune, off-site copy or restore; the permission keys named in the plan all exist.

### 16.2 Corrections to earlier sections (already patched inline unless noted)
- Hand-written `ActivityLog::create` call sites: **12**, not 25 (the 25 was the reference's model count). Observers cover 28 models.
- Report PDFs: the accounting reports (ledger, trial balance, income statement, balance sheet, day/cash/bank book) already have PDFs. The gap is the **IRD tax reports**.
- Book columns: both books lack **Export Sales and Discount**, and carry extra Capital and Round Off columns.
- `ActivityLog::record()` does not exist; T-L2 creates it. The 12 call sites use `$actor->id` in some places and `Auth::guard('web')->id()` in others; normalise them.
- Item/Customer/Supplier/Brand/Store/Agent/Project/ItemCategory/ItemSubcategory/ItemVariety/ItemUnit deletes are hard deletes and unlogged (Account, AccountGroup, AccountSubgroup are logged by hand).
- Row #1's pointer to "#21" was wrong (patched).
- Cancelled Documents has a route but **no nav entry**; add one. The print-log route file says it isn't required by `routes/tenant.php` - **verify it is wired** before relying on the Print Log report.
- `todo/DEFERRED.md:7` ("in-place editing is immutable by design") is stale since amend shipped 2026-12-11; update it and `mem.md` (coordinator-owned). `DEFERRED.md:17` defers CBMS; Phase 5 overrides that and **needs your explicit sign-off**.
- Per-branch numbering is a deliberate opt-in (`plans/12-multi-branch.md`), not a bug.
- Not verified: which database holds the `sessions` table for tenants (inferred tenant DB from middleware order); check before relying on session isolation.

### 16.3 Reference-app corrections (for porting)
Five reference files named in the plan **do not exist**; use these instead:
- `SalesDirectCancelEligibility`: the direct-cancel logic is in `app/Support/IrdBilling.php`, `app/Support/Compliance/ComplianceProfile.php`, `app/Actions/Payment/RefundOrderPaymentsAction.php` and the two IrdBillingSettings controllers.
- `CorrectedOrdersReportService`, `EditOrderChooserModal.vue`: not found; locate by grepping for "corrected" before porting.
- `ActivityLogView.vue`: the activity-log view is `resources/js/main/views/settings/activity-logs/index.vue`.
- `pdf_schedule6_sales_book.blade.php`: not found; Schedule 6 logic is in `app/Helpers/Schedule6Helper.php` and the invoice views.
Real paths: CBMS code is under `app/Services/` (`CbmsInvoiceService.php`, `Cbms/LiveHttpCbmsClient.php`, `Cbms/SimulationCbmsClient.php`, `Cbms/CbmsClientContract.php`); SuperAdmin CBMS UI is `resources/js/superadmin/views/cbms-logs/CbmsLogs.vue` with `app/SuperAdmin/Http/Controllers/Api/CbmsInvoiceLogController.php`.

CBMS facts confirmed in reference code: endpoints `{base_url}/api/bill` and `/api/billreturn` (default base `https://cbapi.ird.gov.np`); `invoice_date`/`credit_note_date` are BS as `YYYY.MM.DD`; `fiscal_year` is `YYYY.NNN` (e.g. `2073.074`, year starts BS month 4); `datetimeClient` is `Y-m-d\TH:i:s` with no offset (a space separator got HTTP 400 live); `taxable_sales_vat = max(0, taxable - non_taxable - export)`; excise/HST/ESF fields hardcoded 0; `isrealtime` always `true`; response 101 means "exists" on `/bill` but "does not exist" on `/billreturn`; `needs_review` only for bill 101 and billreturn 101/105; claim lock with 30-minute stale recovery to `failed` (never auto-resent); timeout 30 s, job `$tries = 1`, `cbms:retry-failed --max-attempts=3`.
- **Do not port the reference's float casts** on money fields; our payload must use `Money` decimal strings.
- The "verified live 2026-09-03" claim is a self-reported manual test, not logged output (`ird/ird-compliant.md:340`); the same file's line 324 still says "not yet verified live". Treat the endpoint behaviour as **unconfirmed until we run our own test** against the IRD test account.
- The reference's `master_bills` is a stored table with a Schedule-5 migration (`printed_by`, `is_bill_printed`, `is_realtime`, `payment_method`, `vat_refund_amount`, `transaction_id`) plus cancellation and print-count columns.
- IRD's test login is documented in the reference's `ird/` docs; take it from there when needed rather than copying it into this repo.

### 16.4 New tasks from the completeness review

| ID | Task | Source rule | Size | Phase |
|---|---|---|---|---|
| T-N1 | Numbering guard for IRD-mode tenants: require `numbering_scope = shared`, or block switching to per-branch once IRD mode is on (D14). | 6(ङ) | S | 1 |
| T-N2 | Schedule 5 as a **stored table** (D9 revised): tenant `master_bills`-style table kept current by an observer on sales, sales returns, cancellations and prints, with a backfill command for existing sales. Replaces the live-query approach in T-F1. | 6(ङ) "table or materialized view" | L | 4 |
| T-N3 | Cancelled and corrected bills stay in Schedule 5 flagged inactive (`Is_bill_Active = 0`), never removed. Schedule 5 "Amount" = taxable + discount; "Sync with IRD" written only on CBMS success. | 6(ज) | S (in T-N2) | 4 |
| T-N4 | Delete protection: audit every master-data delete path; block deleting any record referenced by posted documents; log old values on every delete; decide soft-delete (D8). Consider a DB-level guard for the financial tables. | 6(ख), 6(ट) | M | 1-2 |
| T-N5 | Record-metadata audit: confirm every financial table carries entry date, time, **effective date** and creating user; add what is missing. (The reference had dropped `created_by` columns at one point.) | 6(घ) | S audit, M fix | 1 |
| T-N6 | Backup rules: back up database **and logs** per fiscal year; retention at least as long as accounting records must be kept, so `backups:prune` must never delete inside that window; documented, tested restore procedure is required, not optional. Promotes T-H1/T-H4. | 6(ड), 8(घ) | M | 6 |
| T-N7 | Hosting checklist for the Schedule 7 paperwork: server and operator registered in Nepal, location pre-notified to IRD, IRD access to the server (read-only inspector access plan). Extends T-R4. | §7 | S | 6 |
| T-N8 | Field-by-field audit of the three invoice formats against Schedule 6: transaction date vs issue date, payment-method mapping (`cash/bank/partial/credit` to Cash/Cheque/Credit/other), discount %, amount in words, signature, abbreviated format has no VAT line, PAN-only invoice has no taxable row. The reference's own audit found a real bug this way. | 6(झ), Sched. 6 | M | 4 |
| T-N9 | Activity-log additions: login/logout and report export/print events. Fold into T-L3. | 6(ग), 6(ञ) | S | 2 |
| T-N10 | Schedule 3 evidence additions: sales report, credit/debit-note-issued report, Copy-of-Original samples, and a Schedule 5 export synced to the CBMS **test** server. Extends T-R5. | Sched. 3 | S | 7 |
| T-N11 | Excise statement: document that the software does not support excise/HST/ESF taxpayers; CBMS payload sends those fields as 0. Put it in the manual and registration documents. | 6(छ) | S | 6 |
| T-N12 | PDF output for the cancelled-documents and corrected-records reports (printable requirement); today cancelled documents is Excel only. Extends T-B4. | 6(ज), 6(ट) | S | 3 |
| T-N13 | Housekeeping: add Cancelled Documents to `nav-items.js` (with `permission`); verify the print-log route is wired in `routes/tenant.php`; update `todo/DEFERRED.md` and `mem.md`; add `MYSQLDUMP_PATH` to `.env.example`; write a deployment runbook (cron `schedule:run`, queue worker, nginx, HTTPS, mysqldump) since `deploy/` has none. | - | S-M | 1 and 6 |

### 16.5 Project-rule additions to every task
- **New permission keys** need a frozen-list grant migration for existing roles (precedent: `2026_12_11_110000_grant_bill_edit_to_existing_admin_and_manager_roles.php`; migrations must not read config), an entry in `todo/permissions/ROUTE-MAP.md`, and the audit test updated. Affected: `sales.correct`, `corrected_invoices.view`, activity-log export, Schedule 5 report, Help page.
- **File-length ceiling (~750):** `Tenant/Sales/Index.vue` is already 748, `Sales/Pos.vue` 718, `Sales/Create.vue` 613, `Central/Tenants/Settings/Edit.vue` 477. T-A7, T-A8, T-D2, T-V2, T-B2, T-A1 and T-C3 UI must go into new components/composables. `Sale.php` (1726 lines) and `SalesReturn.php` (2184) have no ceiling rule, but put new logic in helpers under `app/Support/Billing/`.
- **Central routes:** T-A1/T-C3 extend `TenantCompanySettingController` (platform guard, `central-tenant-settings.php`); CBMS log pages (T-C9) go in a separate central route file. The `can:` rule applies to tenant routes only.
- **Coordinator-owned wiring** also includes `bootstrap/app.php` (trustProxies) and `routes/console.php`.
- **New migrations** are dated `2026_12_12` or later, additive, string columns not enums, no `->change()`, index names at most 64 characters, `tenant_id` as string.
- `resources/ird-documents/` (T-R1) is a new top-level folder and needs your approval before creation.
- Pre-existing, unrelated: `decimal:2` casts remain in `Agent.php:32` and `ItemVariety.php:27` (AGENTS.md rule says use `App\Casts\Decimal`).

### 16.6 Decisions revised or added

| ID | Decision | Recommendation |
|---|---|---|
| D9 (revised) | Schedule 5: live query vs stored table | **Stored table** (6(ङ) says "table or materialized view"; the approved reference stores `master_bills`). Costs more (T-N2), but gives CBMS sync fields a home. |
| D14 | Branch numbering for IRD-mode tenants | Require shared scope (T-N1). Confirm with a Nepali accountant / IRD if any tenant needs per-branch. |
| D15 | XML export | Keep. The procedure reads "Excel OR XML AND PDF" in our notes, so Excel alone may satisfy the "or"; the reference ships XML anyway. Check the Nepali original in the reference's `software karyabidhi.pdf` if cost matters. |
| D16 | CBMS timing | 8(ग) requires sending at the time of issuing for **designated** taxpayers. Build real-time first; make nightly mode optional and later. |
| D17 | Scope trims (below) | Recommended, needs your OK. |
| D8 (upgraded) | Master-data deletes | Required by 6(ख)/6(ट), not just logging: T-N4 blocks deletes of referenced records. |

**Scope-trim candidates (D17).** The completeness reviewer judged these as beyond what IRD requires. My recommendation per item:
- Collapse the three flow flags in T-A1 (`cancel_flow_enabled`, `correction_flow_enabled`, `direct_cancel_enabled`) into **one IRD-mode flag**: cut.
- Direct cancel (T-A8, preview endpoint, T-B1 `cancellation_type`) and the edit chooser modal (T-A7): **defer**. IRD requires cancel with a reason and corrections as new entries, which credit note plus replacement already gives.
- Nightly sync (`cbms_sync_mode`, `cbms:sync-nightly`): defer per D16.
- CSV export in T-L6: **cut**.
- IP / user-agent capture (T-L2, T-D1): **keep** (cheap, strengthens the audit trail), though IRD only asks for user, date and time.
- Registration tooling T-R2/T-R3 (registry UI, ZIP, editable page): simplify to downloadable documents, no editing UI.
- T-C9: keep a status list and needs-review view; defer the resolution workflow.
- HSTS, CSP check, off-site backup copy and failure alerts: keep as good practice, lower priority than IRD gates.

### 16.7 Phase adjustments
- **Phase 1** adds T-N1, T-N4 (audit), T-N5 (audit), T-N13 (nav, DEFERRED/mem updates, env).
- **Phase 2** adds T-N9 and the delete-logging part of T-N4.
- **Phase 3** (if D17 is accepted) shrinks to: T-A2 lock, T-A9 cancel gating, T-B2 watermark, T-B3 reason minimum, T-A3/T-A4 correction flow, T-A6 unlinked-return restriction, T-D2 print history, T-B4 + T-N12 reports. Direct cancel, chooser modal and `cancellation_type` move to a deferred list. An `unlinked` return policy for existing records must also be decided in T-A6.
- **Phase 4** uses T-N2/T-N3 (stored Schedule 5 with observers and backfill) instead of the live query, and adds T-N8. T-V1/T-V2 include the Discount column.
- **Phase 5** builds real-time CBMS first and nightly only if needed. The job must carry the `Tenant` and wrap its work in `$tenant->run()`, calling `tenancy()->end()` on failure (the project's existing pattern; `Tenant::run()` has no try/finally). Commands loop with `Tenant::query()->...->each(fn ($t) => $t->run(...))`. The first live call must be our own test against the IRD test account.
- **Phase 6** adds T-N6 (retention tied to the legal period, restore procedure mandatory), T-N7, T-N11 and the deployment runbook.
- **Phase 7** adds T-N10.

### 16.9 Decisions accepted (2026-12-12, "go as per your recommendation")

D1 one tenant-DB IRD-mode flag. D2 lock at first print; D3 amend only for unprinted bills. D4 unlinked returns disallowed in IRD mode. D5 `is_export` flag. D6 CBMS credentials in tenant DB, encrypted, SuperAdmin-only. D7 printed/sent bills cancel via credit note. D8 block deletes of referenced records + log old values. D9 stored Schedule 5 table. D14 shared numbering in IRD mode. D15 keep XML. D16 real-time CBMS first. D17 all scope trims accepted (keep IP/user-agent capture and HTTPS hardening). CBMS is signed off (`todo/DEFERRED.md` to be updated in T-N13). `resources/ird-documents/` approved for Phase 6. Phase 1 started.

**Legacy note.** The legacy app (`day_khata`) never locks an invoice after printing, has no IRD/CBMS, and on edit keeps superseded ledger rows flagged `cancel=1`. Existing tenants therefore expect free editing; the IRD-mode flag must default to off so only opted-in tenants get the lock. T-A5 (keep original lines on amend) is a regression fix, not optional.

### 16.9a Phase 1 status (2026-12-12)

Built and reviewed (three narrow reviewers, no blocking defects): T-A1 `company_settings.ird_mode_enabled` (default off) with central form toggle; T-N1 numbering guard both ways (IRD on is refused while any year is per-branch, per-branch is refused while IRD is on); T-C1 delete guards on `Sale`, `SaleLine`, `SalesReturn`, `PrintLog` (the `PrintLog` rows are fully append-only); T-D1 `print_logs.ip_address` / `method`; T-S1 HSTS (production, secure requests only); T-N13 (Cancelled Documents report link, `DEFERRED.md`, `.env.example`). Audits T-N4 and T-N5: see 16.10.
Not done: T-S2 `ForceHttps` / `trustProxies` and T-S3 cookie settings (need the production proxy setup confirmed). `PrintLog.method` is `pdf` for every real print (POS bills print through `/sales/{sale}/print`); tagging POS needs an explicit signal from the POS flow. Known and left to T-A5: `Sale::retireForAmendment()` still mass-deletes `SaleLine` rows (query-builder deletes bypass the guards). `SaleReturnLine` has no guard yet.

### 16.10 Phase 1 audit results (T-N4, T-N5), 2026-12-12

**T-N4 master-data deletes.** No model uses SoftDeletes. Account, AccountGroup/Subgroup, Project, Area, Role, Branch, JournalVoucher(+lines) are already blocked when referenced. Unguarded, ranked by impact on issued documents (fix = usage check in a `deleting` hook modelled on `Account::deletionBlocker`, plus an old-values audit row; switch posted-document `nullOnDelete` FKs to `restrictOnDelete` in a new migration):
1. **ItemUnit** delete (`ItemController::destroyUnit`, `items.edit` only): `nullOnDelete` FKs blank `item_unit_id` on posted sale/purchase/return lines. Worst finding.
2. **Customer / Supplier** delete: no usage query beyond DB FKs, raw 500 on FK hit; parties with only opening-balance or receipt/payment ledger rows are deletable; unlinked credit/debit notes lose their party (`sales_returns.customer_id`, `purchase_returns.supplier_id` are `nullOnDelete`).
3. **Agent** delete: `sales.agent_id` is `nullOnDelete`, strips the agent from posted sales.
4. **Item** delete: FK-blocked for lines and movements, but items used only by quotations or unlinked return lines may be deletable; cascades to `item_units`.
5. **Store** delete: FK-blocked with a raw error; `Store::hasMovementsOrDocuments()` exists but is unused.
6. Brand, ItemCategory, ItemSubcategory, ItemVariety: low ledger impact, no usage check.
7. Raw query deletes bypass guards: `PartyMerge.php:344`, `CombinedParty.php:401`. Verify they re-point ledger lines first.
8. The observer covers neither Item/Customer (create only) nor Supplier, Brand, Store, Category, Variety, ItemUnit, Agent, Branch, and its `deleted` hook stores no old values for any model.
Decision: fix 1-5 and 8 in Phase 2 (T-N4); 6-7 are lower priority.

**T-N5 record metadata.** Headers of sales, returns, purchases, capital documents, journal vouchers, receipts and payments all carry `created_at` (time), a NOT NULL `created_by` and a transaction `date`; every create path sets the user and no console/seeder writes financial rows. Gaps: (a) `item_stock_movements` has no creating user (add nullable `created_by`, fill from the actor); (b) `activity_logs.user_id` is null for console, queue and impersonation writes (add an actor label); (c) entry time and creator are not shown on printed invoices/notes (confirm with accountant before changing templates); (d) minor: `capital_purchase_settlements.created_by` and `print_logs.printed_by` are nullable. Extra finding: `Sale.php:884-885` and `Purchase.php:537` hard-delete old lines and stock movements on amend (T-A5).

### 16.8 Still unverified
Production infrastructure (hosting location, TLS, nginx, `.env`), the tenant `sessions` table location, the 12 manual log call sites' consistency, whether `PrintLog` is written for credit/debit-note prints, purchase and purchase-return edit/cancel parity, whether the Excel exports match IRD column specs, and live CBMS behaviour today.

### 16.11 Phase 2 status (audit trail), 2026-12-12

Built and reviewed (4 narrow reviewers), not yet run by the user:
- T-L1/L2/L4: `activity_logs` gains `old_values`, `ip_address`, `user_agent`, `source`, `user_name`; observer writes old/new values (created = snapshot in `changes`, updated = new in `changes` + old in `old_values`, deleted = snapshot in `old_values`); redaction = hidden attrs + `EXTRA_REDACTED` (Item/ItemUnit `purchase_rate`); `ActivityLog` is append-only at model level; `ActivityLog::record()` helper added (the 12 manual `create()` call sites were left alone, the `creating` hook fills their metadata).
- T-L3: observer now covers Item, Customer, Supplier, ItemUnit, ItemCategory, ItemSubcategory, Brand, Store, Branch, Agent, Project, Notice, CompanySetting (full) and Backup (created only). Not observed on purpose: VoucherSequence (counter churn), PrintLog (already append-only). Login/logout and report export/print events (T-N9) are NOT done yet.
- T-N4: `deletionBlocker()` + `GuardsAgainstDeletion` on Item, ItemUnit, Customer, Supplier, Agent, Store; 10 posted-document FKs switched to RESTRICT; list pages now toast the refusal. Brand/ItemCategory/ItemSubcategory/ItemVariety and the raw-query deletes in PartyMerge/CombinedParty remain unguarded (low priority).
- T-N5(a): `item_stock_movements.created_by` (filled by a `creating` hook). (b) actor label for impersonation/queue: `source` covers console only; impersonation still unlabelled.
- T-L5: diff modal. T-L6: PDF (newest 1000 rows) and Excel export, permissions `activity_log.print` / `.export` granted to roles holding `activity_log.view`.

Known/accepted: existing `SalesReturnCommissionTest` ("SAL-07 ... deleted agent") deletes an agent with a posted sale and now throws; query-builder writes bypass model guards; Excel export is offset-chunked (not a point-in-time snapshot); one extra user-name query per log row; client IP is the proxy's until trustProxies is configured (open HTTPS/proxy question); deploy must run `tenants:migrate` before serving the new code.

### 16.12 Phase 3 status (editing, corrections, cancellation), 2026-12-12

Built (all behaviour gated by the IRD-mode flag; with it off nothing changes except new cheap read-only columns):
- T-A2: `Sale::isFinalized()` (a print-log row exists; `isSentToIrd()` is a stub for Phase 5), `isIrdLocked()`, blocker in `editBlockers()` (re-checked under the row lock in `amend()`). `print()` now re-reads the sale under the same row lock, writes the print-log rows and builds the PDF inside one transaction (a render failure rolls the print log back).
- T-A9/T-B3: `Sale::cancel()` refuses a printed bill in IRD mode (credit-note path only); cancel reason needs 10+ characters in IRD mode only.
- T-A3/T-A4: migration `2026_12_12_140000` (`sales.replaces_sale_id` unique FK, `sales_returns.credit_note_kind`). `SalesCorrectionService` (`app/Support/Billing/`): `correct()` = full credit note (kind `correction`, refund through the sale's own payment split) plus a replacement bill dated today under a new number; `cancelWithCreditNote()` = credit note only (kind `cancellation`). All-or-nothing in one transaction, original row never modified, one ActivityLog row. New permission `sales.correct` (granted by migration `2026_12_12_150000` to every role holding `sales.edit`; added to the Manager template). The correction form opens through `GET /sales/{id}/edit`, so it needs both `sales.edit` and `sales.correct`.
- T-A6/D4: unlinked sales returns refused in IRD mode (model, controller, UI button hidden). Existing unlinked returns stay.
- Credit notes issued by the correction flow, and any credit note against a printed bill, cannot be cancelled in IRD mode.
- T-B2: diagonal CANCELLED stamp (date and reason) on the three IRD invoices and the thermal receipt (`pdf/partials/cancelled-watermark.blade.php`, a direct child of `<body>`; first copy only). Credit-noted originals are not stamped.
- T-D2: print-history panel in the sale view modal (needs `print_log.view`); Edit/Cancel row actions, badges (Printed / Corrected / Cancelled by credit note) and cancel-by-credit-note dialog on the sales list.
- T-B4/T-N12: Corrected / Credit-Noted Invoices report (page, Excel, PDF) and a PDF for Cancelled Documents. Both reuse `cancelled_documents.view/export`.

Not done / known limits:
- T-A5 dropped: a printed bill can no longer be amended, and an unprinted one was never issued, so `retireForAmendment()` still deletes lines of an unprinted bill (ActivityLog snapshot kept).
- Direct cancel (T-A8), chooser modal (T-A7), `cancellation_type` (T-B1) and print-log export (T-D3) are deferred per D17.
- The sales list "Total (filtered)" row counts a corrected original and its replacement both (gross, as returns already were).
- Row hints on an already open sales list go stale after printing in another tab (edit() re-checks and opens the right form).
- A credit note against a bill with a negative-quantity adjustment line, a zero-value bill, or a future-dated bill cannot be issued by this flow (refused with a message).
- The migration adds a unique index plus FK on `sales` (table rebuild on MySQL): run in a quiet window; rollback on MySQL still to be checked.

### 16.13 Phase 4-5 status (export sales, report formats, Schedule 5, CBMS), 2026-12-14

No production data exists (user, 2026-12-14), so no backfill commands or data migrations were written. All behaviour is gated by `ird_mode_enabled` (CBMS also by `cbms_enabled`). Migrations `2026_12_14_100000` to `130000` need `tenants:migrate` (MySQL rollback check still open); run `event:cache` on deploy.

Built:
- **Export sales (D5):** `sales.is_export` (zero-rated FULL tax invoice only; forces `force_non_taxable`; linked returns inherit it). Export Sales and Discount columns in the Sales VAT Book, Unified VAT Register and Sales Return Register (+ Excel). Invoice templates: discount %, export note, abbreviated payment/taxable rows, credit/debit-note fixes. TDS, Sales Register and Purchase Register exports.
- **Schedule 5 (T-N2/T-N3/T-F1):** stored `master_bills` (observer + explicit sync call in `Sale::issue()`; CBMS-sync columns refreshed by `CbmsSendService`); report at `/reports/schedule-5` (page, Excel, PDF, XML) under `tax_reports.view/export`; inactive rows are listed but excluded from totals. XML element names are our own: check against the IRD sample.
- **CBMS:** contract + simulation + `LiveHttpCbmsClient` (https only, no redirects, password never stored/logged); encrypted credentials (SuperAdmin-only, Central settings card); `cbms_invoice_logs`; `CbmsPayloadBuilder` (exact decimals as bare JSON numbers), `CbmsInvoiceService` (queue), `CbmsSendService` (atomic claim, stale-claim recovery, retry rules, billreturn only after its bill is `sent`, document read under row lock so an edit cannot race a send), `CbmsDispatcher` + `SendCbmsDocumentJob` (after-commit, tenant id carried in the job), commands `cbms:send-pending` (hourly), `cbms:retry-failed` (:30), `cbms:sync-nightly` (00:05 Asia/Kathmandu), `cbms:queue-pending`. `Sale::isSentToIrd()` reads the log; `amend()`/`cancel()` refuse while a send is in flight. `config/queue.php`: database queue pinned to the central connection.
- **Audit (T-N9):** login/logout/failed-login/impersonation events in the activity log.

Not done / known limits:
- T-C9 status UI (log list, retry, needs-review resolution incl. a person-triggered "mark as sent after checking the IRD portal"), sales-list sync badges.
- A bill IRD already holds (needs_review "exists", or failed with an uncertain send) is not treated as sent for the edit lock.
- A bill IRD accepted whose resend returned 101 stays `needs_review` and blocks its credit notes until marked sent by hand.
- Cancelling a sent bill outright (D7) sends no billreturn; only the credit-note correction path reports it.
- Quotation-to-sale conversion cannot carry the export flag; BS calendar throws after ~2034; ~30-40 extra queries per sale post (constant).
- Credit-note `amount` is net (invoice amount is gross); no round-off column; `total_sales` includes round-off (confirm IRD accepts on the test account); `master_bills` BS date uses `-`, CBMS logs use `.`.
- Tests the user should expect to fail: `VatReportExportTest` (column indexes), `SalesPurchaseReportTest`/`VatSalesPurchaseReportFormatsTest` (Non-Taxable on export sales), `SalesReturnCommissionTest` (deleted agent, by design). No tests were written for any of this.
- Still open: Phase 6 (backup prune/retention, failure alerts, restore doc, manual + Help page, HTTPS/trustProxies, registration docs, runbook), T-V1 Sales/Purchase Book PDFs, T-E1/E2 XML helper and report PDFs, Phase 7 sign-off.

### 16.14 T-C9 status UI (2026-12-14)
Done:
- Central (platform admin) CBMS log screens per company: `/tenants/{tenant}/cbms-logs` (list with status chips, filters, search), a detail page with request/response, Retry (synchronous `CbmsSendService::retryFailed` inside `$tenant->run()`), and "Mark as sent" (note + confirm; `CbmsLogResolution::markSent`, one conditional UPDATE failed/needs_review -> sent, refreshes Schedule 5 sync columns, dispatches the send jobs of credit notes that were waiting on that bill). Both actions are written to `PlatformAdminActivityLog` (`cbms.retry`, `cbms.mark_sent`). Files: `routes/central-cbms-logs.php`, `CbmsLogController`, `CbmsLogResolution`, `resources/js/pages/Central/Tenants/CbmsLogs/**`, a "CBMS logs" button on the central tenant page.
- Tenant side, read-only: a sync badge on the sales list and the sale view modal (`cbms_status`, `cbms_needs_attention`). The log's internal `error_message` is never sent to tenant staff. The sales-list lock badge now reads "Locked" (printed or sent to IRD).
Known limits / decisions:
- Retry and mark-sent are open to every platform admin (no `can:platform-owner` gate). Mark-sent is a compliance assertion; gating it to the owner is a one-line middleware change.
- A manually marked row shows in Schedule 5 as a realtime sync (`is_realtime` is true for any `sent` row).
- Mark-sent does not check that the sale/return is still posted.
- Credit-note logs (billreturn) are not shown in the tenant sales-return screens yet, only bill logs on the sales list/modal.
- Still open: edit lock for uncertain sends (needs_review "exists", uncertain/stale failed).

### 16.15 Report PDF and XML (T-V1, T-E1, T-E2), 2026-12-15
Built, not yet run: PDF and XML downloads for the sales and purchase VAT books and the sales and purchase return registers. `TaxBookFormat` holds the column layouts, `TaxBookXml` renders XML, `pdf/tax-book.blade.php` is the A4 landscape PDF (BS period header, totals row), and `TaxBookDownloadController` reuses the payload builders behind the screen and Excel export. Routes `/reports/{book}/pdf` and `/xml` carry the same `can:` gates as each book's Excel route; PDF/XML buttons added to the four Vue pages. Test: `tests/Feature/Tenant/Reports/TaxBookDownloadTest.php`.
Not covered: PDF/XML for the Sales and Purchase Registers and the Unified VAT Register, the exact 10-column Schedule 6 2(क) layout (the PDF uses the on-screen columns), and XML element names, which are our own and need a check against any IRD sample.

### 16.16 Parallel pass, 2026-12-15 (all written, none run)
- **Registers (T-E1/E2 rest):** PDF + XML for Sales Register, Purchase Register and Unified VAT Register (`RegisterFormat`, `RegisterXml`, `RegisterDownloadController`, `pdf/register.blade.php`). The register queries moved into `SalesPurchaseReportController::salesRegisterPayload()/purchaseRegisterPayload()`.
- **Backups (T-H1, T-H3, T-N6):** `backups:prune` (retention `BACKUP_RETENTION_DAYS`, default 2555, floor 365, always keeps the latest 3 completed), scheduled 20:30 Asia/Kathmandu; `backups:run-daily` mails active platform admins and exits non-zero on failure. Still open: T-H2 off-site copy, T-H4 restore procedure.
- **HTTPS (T-S2/S3):** `ForceHttps` middleware (`FORCE_HTTPS_REDIRECT`), `URL::forceScheme`, `TRUSTED_PROXIES` in `bootstrap/app.php`, `.env.example` entries. Production must set `TRUSTED_PROXIES` before the redirect, and `SESSION_SECURE_COOKIE=true`.
- **Tests:** `tests/Feature/Tenant/Ird` (34), `tests/Feature/Tenant/Cbms` (60), `Reports/TaxBookDownloadTest`, `Reports/RegisterDownloadTest`, `Console/BackupRetentionAndAlertTest`, `ForceHttpsTest`.
- **Known gaps:** a correction credit note is cancellable again if IRD mode is switched off; `Schedule5Report` search escapes `%`/`_` without an `ESCAPE` clause (fails on SQLite only); `CbmsInvoiceLogFactory` uses dashed BS dates while the service writes dotted.

### 16.17 Remaining-items pass (2026-12-15)

Built, untested: `backups:restore` (scratch DB by default); manual PDF + Help page (`help.view`, grant migration `2026_12_15_100000`); IRD registration documents (`resources/ird-documents/`, Central page, `config/ird_registration.php`, hosting facts are placeholders); `MYSQLDUMP_PATH` moved to `config/backup.php`; SaleReturnLine and Brand/Category/Subcategory/Variety delete guards (in-use deletes are now refused for all tenants); `Agent`/`ItemVariety` Decimal casts; Schedule 5 `ESCAPE '!'`; correction/cancellation credit notes never cancellable; CBMS retry/mark-sent owner-only and mark-sent requires a posted document; print-log Excel/PDF export (T-D3, `activity_log.export`); impersonation `source` label; credit-note CBMS badge on the returns list; POS prints tagged `pos`.
Still open: T-H2 off-site backup (D13), backup checksum column, live CBMS test, audit re-run, paperwork.

### 16.18 Audit and fix pass (2026-12-15)

Five read-only audits (bill lock/corrections, CBMS, reports/exports, new code, ledger verification) found no critical bugs. Fixed, **untested** (nothing run):

- Trusted proxies now come from `config('app.trusted_proxies')` (applied in `AppServiceProvider`), so `config:cache` no longer drops them.
- `backups:restore`: testable seam, refuses central/system/other-tenant targets, hyphenated tenant DB names accepted, scratch names capped at 64 chars. Run `tenants:migrate` after restoring an old dump.
- Reports: 1000-row PDF cap with note, `PostedCount`, `issued` entry value, `mb_scrub`, print-log filter validation, LIKE escaping, register Excel reuses the shared payload builders.
- Credit notes: no future dates, IRD date order per series, request prints no longer burn the "Original" (and show no stamp), printed or sent credit notes cannot be cancelled, ItemVariety blank price, PrintLog first-print race.
- CBMS: mark-sent refuses never-sent rows and needs the bill `sent` for credit notes (audit row in the same flow); 101 message; send loop stops after 3 consecutive unreachable results; completed backups inside retention cannot be deleted and deletes are logged.
- BS calendar covers 2000-2090 (the "throws after ~2034" note in 16.13 is stale).

Open decisions: lock when `ird_mode_enabled` is off, credit-note auto-retry on timeout, true nightly-mode deferral, wider never-queued sweep, tamper-evident hash chain + backup checksum, separate invoice series per type, print as POST.
