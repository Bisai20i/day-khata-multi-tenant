# Data Integrity and Audit Controls

**Applicant:** {{APPLICANT_NAME}} (PAN {{APPLICANT_PAN}})
**Software:** {{SOFTWARE_NAME}}, version {{SOFTWARE_VERSION}}

This document describes how the software keeps billing and accounting records complete,
unaltered and traceable. Every control below is enforced in the application code. Controls
marked "IRD mode" apply to a business once its IRD-mode setting is switched on by the platform
administrator; it is off by default so that businesses not registered for electronic billing
keep their previous workflow.

## 1. Separation of each business's data

- Every business (tenant) has its own physical database, created and selected by the
  stancl/tenancy package. Queries made while serving one business can only reach that
  business's database.
- Backup files are stored per business under `backups/<tenant id>/` and are only ever
  located from the current business's own id, never from a value the user typed.

## 2. Invoice numbering

- Invoice, credit-note and debit-note numbers are issued from a sequence per fiscal year;
  a number is never reused.
- In IRD mode the numbering must be one shared series for the whole business. Switching IRD
  mode on is refused while any fiscal year uses per-branch numbering, and per-branch numbering
  is refused while IRD mode is on.

## 3. Locking issued invoices

- In IRD mode an invoice is locked as soon as it is printed for the first time or sent to the
  IRD (CBMS). A locked invoice cannot be edited or deleted.
- An unprinted bill may still be amended; the change is recorded in the activity log.
- Every print is written to an append-only print log (date, time, user, IP address and
  method). The first print is marked "Original"; every later print is marked
  "Copy of Original - N".

## 4. Cancellation and correction

- In IRD mode a printed invoice cannot be cancelled in place. It is reversed by issuing a
  credit note, optionally followed by a replacement invoice under a new number. The original
  invoice row is never modified.
- A cancellation reason is mandatory (at least 10 characters in IRD mode, at most 500).
- Cancelled and corrected invoices stay in the books and in the Schedule 5 materialised
  register, flagged inactive. They are listed on the Cancelled Documents and the Corrected /
  Credit-Noted Invoices reports, both available as PDF and Excel.
- In IRD mode a credit note can only be issued against an existing invoice.

## 5. Deletion protection

- Issued sales, sale lines, sales returns and their lines cannot be deleted; the model refuses
  the delete.
- Master records that posted documents refer to (items, units, customers, suppliers, agents,
  stores, accounts and account groups) cannot be deleted while they are referenced. Database
  foreign keys on posted documents use RESTRICT, so the database refuses the delete as well.

## 6. Audit trail

- An activity log records who created, changed or deleted a record, with the old and new
  values, date and time, IP address, browser (user agent) and whether the change came from a
  web request or a console job. Logins, logouts, failed logins and impersonation are logged.
- Activity-log and print-log rows are append-only: the application refuses to update or delete
  them.
- Platform-administrator actions (tenant changes, settings, CBMS retries, backup restores) are
  recorded in a separate central audit log.
- The activity log can be printed (PDF) and exported (Excel) by users holding the matching
  permissions.

## 7. Exact arithmetic

All money and quantity calculations use exact decimal arithmetic (2 decimal places for money,
4 for quantities) with a single half-up rounding rule. Floating-point arithmetic is not used
for amounts, so totals, VAT and register figures always agree to the paisa.

## 8. Access control

- Every screen and report is protected by a named permission; roles are configured per
  business. Some actions, such as creating and downloading database backups, are limited to the business owner.
- Login attempts are rate-limited. Platform administrators can protect their accounts with
  two-factor authentication.
- Production is configured with HTTPS-only session cookies (`SESSION_SECURE_COOKIE=true`); see the deployment runbook.

## 9. Reporting to the IRD (CBMS)

When CBMS reporting is enabled for a business in IRD mode, each invoice and credit note is
sent to the IRD's CBMS API at the time it is issued. Each document has exactly one sync log
row; a send in progress is claimed atomically so the same document is never sent twice at
once. Failed sends are retried by a scheduled job and are visible to the platform
administrator. Credit notes are only sent after their original invoice has been accepted.
