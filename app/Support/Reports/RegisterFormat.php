<?php

namespace App\Support\Reports;

use InvalidArgumentException;

/**
 * Column layouts of the Sales Register, Purchase Register and Unified VAT
 * Register for their PDF and XML downloads (ird.md #10).
 *
 * Sibling of TaxBookFormat: it only describes columns. Rows and totals come
 * from the builders behind the screen and the Excel export.
 *
 * Column types: `date` (AD value, rendered BS first), `text`, `entry`
 * (issued / cancelled) and `money` (exact 2-decimal string, never a float).
 * Money columns always trail the text columns.
 */
final class RegisterFormat
{
    public const SALES_REGISTER = 'sales-register';

    public const PURCHASE_REGISTER = 'purchase-register';

    public const VAT_REGISTER = 'vat-register';

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return [self::SALES_REGISTER, self::PURCHASE_REGISTER, self::VAT_REGISTER];
    }

    /**
     * @return array{title: string, root: string, row: string, note: string, columns: list<array{key: string, label: string, element: string, type: string}>}
     */
    public static function for(string $slug): array
    {
        return match ($slug) {
            self::SALES_REGISTER => [
                'title' => 'Sales Register',
                'root' => 'SalesRegister',
                'row' => 'Invoice',
                'note' => 'Cancelled invoices are listed for the audit trail but are not counted in the totals. Amounts are in NPR.',
                'columns' => [
                    self::col('sn', 'S.N.', 'SN', 'text'),
                    self::col('date', 'Date', 'Date', 'date'),
                    self::col('invoice_number', 'Invoice No.', 'Invoice_No', 'text'),
                    self::col('invoice_type', 'Type', 'Invoice_Type', 'text'),
                    self::col('chalani_number', 'Chalani No.', 'Chalani_No', 'text'),
                    self::col('customer', 'Customer', 'Customer_Name', 'text'),
                    self::col('payment_mode', 'Payment', 'Payment_Mode', 'text'),
                    self::col('status', 'Entry', 'Entry', 'entry'),
                    self::col('subtotal', 'Total Sales', 'Total_Sales', 'money'),
                    self::col('nontaxable_amount', 'Non-Taxable', 'Non_Taxable_Sales', 'money'),
                    self::col('taxable_amount', 'Taxable', 'Taxable_Amount', 'money'),
                    self::col('vat_amount', 'VAT', 'VAT_Amount', 'money'),
                    self::col('round_off', 'Round Off', 'Round_Off', 'money'),
                    self::col('total', 'Total', 'Total', 'money'),
                ],
            ],
            self::PURCHASE_REGISTER => [
                'title' => 'Purchase Register',
                'root' => 'PurchaseRegister',
                'row' => 'Bill',
                'note' => 'Trading purchases only. Cancelled bills are listed for the audit trail but are not counted in the totals. Amounts are in NPR.',
                'columns' => [
                    self::col('sn', 'S.N.', 'SN', 'text'),
                    self::col('date', 'Date', 'Date', 'date'),
                    self::col('voucher_number', 'Voucher No.', 'Voucher_No', 'text'),
                    self::col('bill_number', 'Bill No.', 'Bill_No', 'text'),
                    self::col('supplier', 'Supplier', 'Supplier_Name', 'text'),
                    self::col('pan_number', 'Supplier PAN', 'Supplier_PAN', 'text'),
                    self::col('payment_mode', 'Payment', 'Payment_Mode', 'text'),
                    self::col('status', 'Entry', 'Entry', 'entry'),
                    self::col('subtotal', 'Total Purchase', 'Total_Purchase', 'money'),
                    self::col('nontaxable_amount', 'Non-Taxable', 'Non_Taxable_Purchase', 'money'),
                    self::col('taxable_amount', 'Taxable', 'Taxable_Amount', 'money'),
                    self::col('vat_amount', 'VAT', 'VAT_Amount', 'money'),
                    self::col('round_off', 'Round Off', 'Round_Off', 'money'),
                    self::col('total', 'Total', 'Total', 'money'),
                ],
            ],
            self::VAT_REGISTER => [
                'title' => 'Unified VAT Register',
                'root' => 'UnifiedVatRegister',
                'row' => 'Transaction',
                'note' => 'Returns are shown as negative lines on their own side. Output VAT and input VAT are totalled separately; net VAT payable is output minus input. Amounts are in NPR.',
                'columns' => [
                    self::col('sn', 'S.N.', 'SN', 'text'),
                    self::col('date', 'Date', 'Date', 'date'),
                    self::col('type', 'Type', 'Type', 'text'),
                    self::col('entry', 'Entry', 'Entry', 'entry'),
                    self::col('document_number', 'Document No.', 'Document_No', 'text'),
                    self::col('reference', 'Against', 'Against_No', 'text'),
                    self::col('party', 'Party', 'Party_Name', 'text'),
                    self::col('party_pan', 'PAN', 'Party_PAN', 'text'),
                    self::col('subtotal', 'Total Before Tax', 'Total_Before_Tax', 'money'),
                    self::col('nontaxable_amount', 'Exempt', 'Exempt_Amount', 'money'),
                    self::col('export_amount', 'Export Sales', 'Export_Sales', 'money'),
                    self::col('taxable_amount', 'Taxable', 'Taxable_Amount', 'money'),
                    self::col('vat_amount', 'VAT', 'VAT_Amount', 'money'),
                    self::col('total', 'Total', 'Total', 'money'),
                    self::col('discount', 'Discount', 'Discount', 'money'),
                ],
            ],
            default => throw new InvalidArgumentException("Unknown register [{$slug}]."),
        };
    }

    /**
     * The value an `entry` column carries in every download. The Sales and
     * Purchase Registers hold the document's own status (`posted`,
     * `cancelled`, ...), while the VAT books and the Unified VAT Register
     * already say `issued` / `cancelled`; a posted document is an issued one,
     * so all registers speak the same vocabulary. Any other status (e.g. a
     * stray `draft`) passes through unchanged rather than being passed off as
     * issued.
     */
    public static function entry(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value === 'posted' ? 'issued' : (string) $value;
    }

    /**
     * Human label of an entry value for the PDF: "Issued", "Cancelled", or
     * the capitalised raw status for anything else.
     */
    public static function entryLabel(mixed $value): string
    {
        $entry = self::entry($value);

        return $entry === null ? '-' : ucfirst($entry);
    }

    /**
     * @return array{key: string, label: string, element: string, type: string}
     */
    private static function col(string $key, string $label, string $element, string $type): array
    {
        return ['key' => $key, 'label' => $label, 'element' => $element, 'type' => $type];
    }
}
