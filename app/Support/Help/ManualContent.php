<?php

namespace App\Support\Help;

/**
 * The text of the user manual (ird.md T-M1, T-M2), in one place.
 *
 * Both the in-app Help page (Tenant/Help/Index.vue, through
 * HelpController::index) and the printable PDF (pdf/user-manual.blade.php,
 * through HelpController::manual) render these sections, so the two can never
 * say different things. Every statement here describes behaviour that exists
 * in the code today (IRD mode, the print lock, the correction flow, reports,
 * CBMS, backups); when that behaviour changes, change this file in the same
 * commit. Nothing here is tenant data: the content is the same for every
 * company.
 *
 * Plain strings only (no HTML): Blade and Vue both escape them.
 */
class ManualContent
{
    /** Shown on the PDF and the page so a printed copy can be matched to a release. */
    public const REVISION = '2026-12-16';

    /**
     * The manual, in reading order. `points` are the practical steps or
     * rules of the section; `note` (optional) is a warning or tip shown
     * apart from them.
     *
     * @return list<array{id: string, title: string, intro: string, points: list<string>, note: string|null}>
     */
    public static function sections(): array
    {
        return [
            [
                'id' => 'getting-started',
                'title' => '1. Getting started',
                'intro' => 'Day Khata keeps the accounts, billing, stock and tax books of one company. Each company has its own separate database.',
                'points' => [
                    'Sign in with the email and password your company owner or administrator gave you. Change your password from your profile.',
                    'What you can see and do depends on your role. The company owner has every permission; other users get only what their role grants (Setup > Roles & permissions). A menu item or button you do not have permission for is hidden.',
                    'Dates are shown in Bikram Sambat (BS) first, with the AD date beside it. Every document belongs to an open fiscal year; a closed fiscal year cannot receive new entries.',
                    'If your company runs several branches, choose the branch you are working in (your active branch). Documents you create are filed under that branch.',
                ],
                'note' => null,
            ],
            [
                'id' => 'sales-and-vat',
                'title' => '2. Sales invoices and VAT',
                'intro' => 'Sales are entered under Sales > Sales (or the POS screen for counter sales). Posting a sale writes its accounting entries and stock movements at once.',
                'points' => [
                    'The invoice type follows the company setting: a full tax invoice, an abbreviated tax invoice (ABIT), or a PAN invoice. When the company allows both full and abbreviated invoices, the cashier picks one per sale.',
                    'An abbreviated tax invoice cannot exceed NPR 10,000.00. Above that amount, issue a full tax invoice.',
                    'VAT is charged at the company\'s default VAT rate (set in Company Setup, normally 13%) on items marked as VAT-able. Non-VAT-able items are shown as non-taxable. A PAN invoice carries no VAT.',
                    'An export sale is a full tax invoice marked as export: it is zero-rated and appears in the Export Sales column of the VAT books.',
                    'All amounts are kept exactly to the paisa. Totals are never rounded silently; an optional round-off is shown as its own line.',
                ],
                'note' => null,
            ],
            [
                'id' => 'ird-mode',
                'title' => '3. IRD e-billing mode',
                'intro' => 'IRD e-billing mode applies the Inland Revenue Department\'s billing software rules to your company. It is off by default and is switched on for your company by the platform administrator on request.',
                'points' => [
                    'IRD mode needs one shared invoice number series for the whole company, so it cannot be switched on while a fiscal year uses separate numbering per branch.',
                    'With IRD mode on, an invoice is locked once it is issued, that is once it has been printed or sent to the IRD. A locked invoice shows a "Locked" badge in the sales list.',
                    'A locked invoice cannot be edited or cancelled directly. It is corrected or cancelled by issuing a credit note (sections 5 and 6).',
                    'A sales return (credit note) must be made against an existing bill; returns without a bill are not allowed in IRD mode. Returns already posted before IRD mode was switched on stay as they are.',
                    'With IRD mode off, none of these restrictions apply.',
                ],
                'note' => 'Issued documents are never deleted. Corrections and cancellations are always recorded as new entries, and the original stays on record.',
            ],
            [
                'id' => 'printing',
                'title' => '4. Printing, originals and copies',
                'intro' => 'Every print of an invoice, credit note, receipt or other document is recorded in the print log.',
                'points' => [
                    'The first print of a document is marked "Original". Every later print is marked "Copy of Original - 1", "Copy of Original - 2" and so on, so a reprint can never pass as the original.',
                    'The print log records who printed the document, when, and which copy it was. Open it from Setup > System > Print Log (needs the print log permission). A sale\'s own print history is also shown in its view window.',
                    'In IRD mode the first print locks the invoice (section 3).',
                    'A cancelled invoice prints with a diagonal CANCELLED stamp showing the cancellation date and reason.',
                ],
                'note' => 'Check an invoice before printing it in IRD mode: once printed, a mistake can only be fixed with a credit note and a replacement bill.',
            ],
            [
                'id' => 'correcting-invoices',
                'title' => '5. Correcting an issued invoice',
                'intro' => 'In IRD mode a locked invoice is corrected, not edited. Use the Edit (Correct invoice) action on the sales list.',
                'points' => [
                    'A correction issues, in one step, a full credit note against the original invoice and a new replacement invoice dated today under a new invoice number. If either part fails, nothing is saved.',
                    'The original invoice is never changed. It stays in the books, offset by the credit note.',
                    'A reason of 10 to 500 characters is required and is stored with the correction.',
                    'Correcting needs both the "Edit posted sales bills" and the "Correct issued sales bills" permissions.',
                    'An invoice that has not been printed or sent to the IRD yet has not been issued, so it can still be edited normally.',
                    'Corrections appear in Reports > Corrected / Credit-Noted Invoices, which links each original invoice to its credit note and replacement.',
                ],
                'note' => 'In IRD mode a credit note issued by a correction, or against a printed bill, cannot itself be cancelled.',
            ],
            [
                'id' => 'cancelling-invoices',
                'title' => '6. Cancelling an invoice',
                'intro' => 'Use the Cancel action on the sales list. A reason is always required (at most 500 characters).',
                'points' => [
                    'In IRD mode the reason must be at least 10 characters long.',
                    'In IRD mode a printed or sent invoice is cancelled by a full credit note: the original invoice stays posted and the credit note offsets it.',
                    'With IRD mode off, or for an invoice that has not been printed or sent yet, the sale is cancelled directly: a reversing accounting entry is posted and its stock is put back.',
                    'A sale cannot be cancelled while it still has receipts or returns against it, or while it is being sent to the IRD.',
                    'Cancelled sales are listed under Sales > Cancelled Sales and in Reports > Cancelled Documents, with the reason, date and user.',
                ],
                'note' => null,
            ],
            [
                'id' => 'audit-trail',
                'title' => '7. Activity log and print log',
                'intro' => 'Day Khata keeps an audit trail that cannot be edited or deleted from the application.',
                'points' => [
                    'The activity log (Setup > System > Activity Log) records who created, changed or deleted a record and when, with the old and new values, the IP address and the browser. Sign-ins, sign-outs and failed sign-in attempts are recorded too.',
                    'Open an entry to see exactly which values changed. The log can be printed to PDF or exported to Excel by users with those permissions.',
                    'The print log (section 4) records every print and reprint.',
                    'Every financial document also stores the user who created it, the time it was entered and its transaction date.',
                    'Records that are used by posted documents (for example customers, suppliers, items and units) cannot be deleted.',
                ],
                'note' => null,
            ],
            [
                'id' => 'tax-reports',
                'title' => '8. VAT books, registers and IRD reports',
                'intro' => 'The tax reports are under Reports > VAT & Tax. Choose a period and press Generate report.',
                'points' => [
                    'Sales VAT Book and Purchase VAT Book: the statutory VAT books, including the Export Sales and Discount columns.',
                    'ABIT Day-wise Summary: the abbreviated tax invoices added up day by day, with the first and last bill number and the number of bills issued and cancelled.',
                    'Sales Return Register (credit notes) and Purchase Return Register (debit notes).',
                    'Unified VAT Register, Sales Register and Purchase Register.',
                    'Schedule 5 Master Bills: every issued invoice and credit note with its print status and IRD sync status.',
                    'Cancelled Documents and Corrected / Credit-Noted Invoices: every cancellation and correction with its reason.',
                    'These reports can be downloaded as Excel and PDF, and the VAT books, return registers, registers and Schedule 5 also as XML. Downloading needs the export permission of the report.',
                ],
                'note' => null,
            ],
            [
                'id' => 'cbms',
                'title' => '9. Real-time reporting to the IRD (CBMS)',
                'intro' => 'When IRD mode and CBMS are both enabled, each invoice and credit note is sent to the IRD\'s Central Billing Monitoring System (CBMS) automatically after it is saved.',
                'points' => [
                    'CBMS is enabled by the platform administrator, who enters your company\'s CBMS username and password. The seller PAN/VAT number must be set first. The password is stored encrypted and is never shown or logged.',
                    'The sales list and the sale view show each bill\'s status: Queued for IRD, Sending to IRD, Sent to IRD, IRD sync failed or IRD needs review.',
                    'A credit note is sent only after the bill it belongs to has been sent.',
                    'Unsent bills are retried automatically every hour. A send that failed because the IRD could not be reached is retried up to 5 times.',
                    'A bill marked "IRD sync failed" or "IRD needs review" needs a person to look at it. Contact your platform administrator, who can see the IRD\'s reply, retry the send, or mark it as sent after checking the IRD portal.',
                    'A bill that has been sent to the IRD is locked, even if it was never printed.',
                ],
                'note' => null,
            ],
            [
                'id' => 'backups',
                'title' => '10. Backups and keeping records',
                'intro' => 'Your company\'s data is backed up automatically every day at 20:00 Nepal time.',
                'points' => [
                    'The company owner can also take a backup at any time and download it from Setup > System > Backups. Only the owner can manage backups, because a backup is a full copy of the books.',
                    'Backups are kept for about seven years by default and never less than one year. The three newest completed backups are always kept.',
                    'The platform administrator is alerted by email if a daily backup fails.',
                    'Keep downloaded backups somewhere safe: they contain all your accounting data.',
                ],
                'note' => null,
            ],
            [
                'id' => 'unsupported-taxes',
                'title' => '11. Taxes this software does not support',
                'intro' => 'Day Khata handles VAT and TDS only.',
                'points' => [
                    'Day Khata does not support taxpayers who must charge excise duty, health service tax (HST) or education service fee (ESF). Do not use it to issue invoices that carry these taxes.',
                    'When invoices are reported to the IRD through CBMS, the excise, HST and ESF fields are always sent as zero.',
                ],
                'note' => 'If your business is liable to excise duty, HST or ESF, use billing software approved for those taxes.',
            ],
        ];
    }
}
