# Registers, ledgers and PDF printing audit

Found 2026-12-23 while adding the item-wise Sales/Purchase Ledger and fixing the registers. Severities use the rubric in
`todo/flags/START.md`. Checked by targeted tests and a browser run in an isolated copy (SQLite, PHP memory limit 128 MB,
10,000 bills). The full suite was not run. "FIXED" changes here are not committed yet.

## Open

### RPT-01 (P2) Excel export of a large Sales or Purchase Register fails
- **OPEN**
- File: app/Http/Controllers/Tenant/Reports/SalesPurchaseRegisterExportController.php:44,68 (SalesRegisterExport, PurchaseRegisterExport)
- Wrong: a big date range fails instead of downloading. Likely cause: the whole workbook is built in memory (log not checked).
- Evidence: both exports returned 500 with 10,000 bills. The XML download of the same range worked.
- Fix: add a streamed CSV download, as BillItemLedgerExport::writeCsv() does for the ledgers. Shorter ranges work meanwhile.

### RPT-02 (P2) Four ageing and debtors tests describe the old reports
- **OPEN**, test only: no report bug found.
- File: tests/Feature/Tenant/Reports/SalesPurchaseReportTest.php:676, 717, 1076, 1160
- Wrong: the reports were redesigned in a7e7442 (2026-11-21) and these tests were not updated.
- Evidence, from reading the code; all four also fail with the committed controller:
  - :676 and :717 filter by `store_id`, which agedReportRules() and agedPartyPayload() no longer use.
  - :1076 posts the opening due as an ordinary journal; the "opening" column now counts only OpeningBalance vouchers.
  - :1160 expects `is_credit_balance`; the row key is now `is_overpaid`.
- Fix: update the tests. First confirm that dropping the store filter from ageing was intended.

### RPT-03 (P2) Two register PDF tests use an untyped mock
- **OPEN**, test only.
- File: tests/Feature/Tenant/Reports/RegisterDownloadTest.php:159 (used by the tests at :200 and :233)
- Wrong: `Mockery::mock()` is returned from `loadView()`, whose return type is the DomPDF class, so a TypeError is thrown
  before anything is checked. The PDF row cap therefore has no working test.
- Fix: use `Mockery::mock(\Barryvdh\DomPDF\PDF::class)`, as BillItemLedgerTest does.

## Fixed

### RPT-04 (P1) Sales and Purchase Register screens crash on a large range
- **FIXED**: the server sends 25, 50 or 100 rows a page and the database sums the totals over the whole range
  (SalesPurchaseReportController::registerPage(), registerTotals()); test in RegisterPaginationTest.php.
- Evidence: 500 at 10,000 bills before; about 3 seconds after, with totals equal to the XML export.
- Note: sorting on the Date (AD) column was removed, because it would sort only the page on screen.

### RPT-05 (P1) Purchase Register shows the wrong number for an edited purchase
- **FIXED**: uses `purchases.purchase_number`, falling back to the voucher number on old rows; test in BillItemLedgerTest.php.
- Wrong: an edited purchase is reposted under another voucher series, and the register showed that voucher's number.
- Note: PDF and XML now show the prefix, `PU-42` instead of `42`.

### RPT-06 (P1) Nepali text prints as "????" in PDFs
- **FIXED**: a document with Nepali text opens as a page the browser prints (app/Support/Printing/PrintablePdf.php and
  BrowserPrintPage.php); English-only documents stay PDFs. Tests in NepaliTextPrintTest.php.
- Limit: only `Pdf::...->stream()` is covered. `output()` and `download()` still go through dompdf, which cannot shape Nepali.
