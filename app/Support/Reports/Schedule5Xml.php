<?php

namespace App\Support\Reports;

use App\Exports\Schedule5Export;
use App\Models\CompanySetting;
use App\Support\Money\Money;
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Carbon;

/**
 * The IRD Schedule 5 master-bill report as an XML document (T-F1): the same
 * rows and totals as the Excel/PDF exports, carrying every column.
 *
 * Built with DOM so every text value is escaped by the serializer; user text
 * is only ever added as a text node, never concatenated into markup. Money is
 * written as the exact 2-decimal string (never a float), booleans as 1/0, and
 * a null value as an empty element.
 */
class Schedule5Xml
{
    /**
     * @param  array{rows?: list<array<string, mixed>>, totals?: array<string, mixed>, filters?: array<string, mixed>}  $report
     * @param  array<string, mixed>  $filters
     */
    public static function render(array $report, array $filters, CompanySetting $company): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->formatOutput = true;

        $root = $document->appendChild($document->createElement('Schedule5'));

        $header = self::child($document, $root, 'Header');
        self::text($document, $header, 'CompanyName', $company->company_name);
        self::text($document, $header, 'CompanyPAN', $company->pan_vat_number);
        self::text($document, $header, 'GeneratedAt', Carbon::now()->toIso8601String());

        $filterNode = self::child($document, $header, 'Filters');

        foreach (['from' => 'From', 'to' => 'To', 'fiscal_year_id' => 'FiscalYearId', 'document_type' => 'DocumentType', 'status' => 'Status', 'sync' => 'Sync', 'search' => 'Search'] as $key => $element) {
            if (($filters[$key] ?? null) !== null && $filters[$key] !== '') {
                self::text($document, $filterNode, $element, $filters[$key]);
            }
        }

        $bills = self::child($document, $root, 'MasterBills');

        foreach (array_values($report['rows'] ?? []) as $row) {
            self::bill($document, $bills, $row);
        }

        $totals = $report['totals'] ?? [];
        $totalsNode = self::child($document, $root, 'Totals');
        self::totals($document, self::child($document, $totalsNode, 'Invoices'), $totals['invoices'] ?? []);
        self::totals($document, self::child($document, $totalsNode, 'CreditNotes'), $totals['credit_notes'] ?? []);
        self::text($document, $totalsNode, 'InactiveCount', (int) ($totals['inactive_count'] ?? 0));

        return (string) $document->saveXML();
    }

    /**
     * One master bill, IRD column order first, then the extra columns.
     *
     * @param  array<string, mixed>  $row
     */
    private static function bill(DOMDocument $document, DOMElement $parent, array $row): void
    {
        $bill = self::child($document, $parent, 'MasterBill');

        self::text($document, $bill, 'Fiscal_Year', $row['fiscal_year_bs'] ?? null);
        self::text($document, $bill, 'Bill_No', $row['bill_no'] ?? null);
        self::text($document, $bill, 'Customer_Name', $row['customer_name'] ?? null);
        self::text($document, $bill, 'Customer_PAN', $row['customer_pan'] ?? null);
        self::text($document, $bill, 'Bill_Date', $row['bill_date_bs'] ?? null);
        self::text($document, $bill, 'Amount', self::money($row['amount'] ?? null));
        self::text($document, $bill, 'Discount', self::money($row['discount'] ?? null));
        self::text($document, $bill, 'Taxable_Amount', self::money($row['taxable_amount'] ?? null));
        self::text($document, $bill, 'Tax_Amount', self::money($row['tax_amount'] ?? null));
        self::text($document, $bill, 'Total_Amount', self::money($row['total_amount'] ?? null));
        self::text($document, $bill, 'Sync_with_IRD', self::flag($row['sync_with_ird'] ?? null));
        self::text($document, $bill, 'Is_Bill_Printed', self::flag($row['is_bill_printed'] ?? null));
        self::text($document, $bill, 'Is_Bill_Active', self::flag($row['is_bill_active'] ?? null));
        self::text($document, $bill, 'Printed_Time', Schedule5Export::timestamp($row['printed_time'] ?? null));
        self::text($document, $bill, 'Entered_By', $row['entered_by_name'] ?? null);
        self::text($document, $bill, 'Printed_By', $row['printed_by_name'] ?? null);
        self::text($document, $bill, 'Is_Realtime', self::flag($row['is_realtime'] ?? null));
        self::text($document, $bill, 'Payment_Method', $row['payment_method'] ?? null);
        self::text($document, $bill, 'VAT_Refund_Amount', self::money($row['vat_refund_amount'] ?? null));
        self::text($document, $bill, 'Transaction_ID', $row['transaction_id'] ?? null);

        self::text($document, $bill, 'Document_Type', $row['document_type'] ?? null);
        self::text($document, $bill, 'Ref_Bill_No', $row['ref_bill_no'] ?? null);
        self::text($document, $bill, 'Bill_Date_AD', $row['bill_date'] ?? null);
        self::text($document, $bill, 'Non_Taxable_Amount', self::money($row['non_taxable_amount'] ?? null));
        self::text($document, $bill, 'Export_Amount', self::money($row['export_amount'] ?? null));
        self::text($document, $bill, 'Inactive_Reason', $row['inactive_reason'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $totals
     */
    private static function totals(DOMDocument $document, DOMElement $parent, array $totals): void
    {
        self::text($document, $parent, 'Count', (int) ($totals['count'] ?? 0));

        foreach ([
            'amount' => 'Amount',
            'discount' => 'Discount',
            'taxable_amount' => 'Taxable_Amount',
            'non_taxable_amount' => 'Non_Taxable_Amount',
            'export_amount' => 'Export_Amount',
            'tax_amount' => 'Tax_Amount',
            'total_amount' => 'Total_Amount',
            'vat_refund_amount' => 'VAT_Refund_Amount',
        ] as $key => $element) {
            self::text($document, $parent, $element, self::money($totals[$key] ?? null));
        }
    }

    private static function child(DOMDocument $document, DOMElement $parent, string $name): DOMElement
    {
        /** @var DOMElement $element */
        $element = $parent->appendChild($document->createElement($name));

        return $element;
    }

    /**
     * Adds `<name>value</name>`; a null value gives an empty element. The
     * value only ever becomes a text node, so the serializer escapes it.
     */
    private static function text(DOMDocument $document, DOMElement $parent, string $name, mixed $value): void
    {
        $element = self::child($document, $parent, $name);

        if ($value === null) {
            return;
        }

        $string = $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string) $value;
        $element->appendChild($document->createTextNode(self::clean($string)));
    }

    /**
     * Drops characters XML 1.0 cannot carry (control codes, invalid UTF-8).
     */
    private static function clean(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');

        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
    }

    private static function money(mixed $value): string
    {
        return Money::of($value ?? '0')->toString();
    }

    private static function flag(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value ? '1' : '0';
    }
}
