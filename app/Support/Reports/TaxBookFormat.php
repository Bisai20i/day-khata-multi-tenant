<?php

namespace App\Support\Reports;

use InvalidArgumentException;

/**
 * Column layouts of the four IRD-facing books and registers that download as
 * PDF and XML (ird.md T-V1, T-E1, T-E2): the sales and purchase VAT books and
 * the credit and debit note registers.
 *
 * It only describes columns. The rows and totals come from the same payload
 * builders that feed the on-screen report and the Excel export, so the four
 * outputs can never disagree.
 *
 * Column types: `date` (AD value, rendered BS first), `text`, `entry`
 * (issued / cancelled) and `money` (exact 2-decimal string, never a float).
 */
final class TaxBookFormat
{
    public const SALES_VAT_BOOK = 'sales-vat-book';

    public const PURCHASE_VAT_BOOK = 'purchase-vat-book';

    public const SALES_RETURN_REGISTER = 'sales-return-register';

    public const PURCHASE_RETURN_REGISTER = 'purchase-return-register';

    /**
     * @return list<string>
     */
    public static function slugs(): array
    {
        return [
            self::SALES_VAT_BOOK,
            self::PURCHASE_VAT_BOOK,
            self::SALES_RETURN_REGISTER,
            self::PURCHASE_RETURN_REGISTER,
        ];
    }

    /**
     * @return array{title: string, root: string, row: string, columns: list<array{key: string, label: string, element: string, type: string}>}
     */
    public static function for(string $slug): array
    {
        return match ($slug) {
            self::SALES_VAT_BOOK => [
                'title' => 'Sales Book (VAT)',
                'root' => 'SalesBook',
                'row' => 'Invoice',
                'columns' => [
                    self::col('sn', 'S.N.', 'SN', 'text'),
                    self::col('date', 'Date', 'Date', 'date'),
                    self::col('invoice_number', 'Invoice No.', 'Invoice_No', 'text'),
                    self::col('buyer_name', 'Buyer', 'Buyer_Name', 'text'),
                    self::col('buyer_pan', 'Buyer PAN', 'Buyer_PAN', 'text'),
                    self::col('entry', 'Entry', 'Entry', 'entry'),
                    self::col('subtotal', 'Total Sales', 'Total_Sales', 'money'),
                    self::col('nontaxable_amount', 'Non-Taxable', 'Non_Taxable_Sales', 'money'),
                    self::col('export_amount', 'Export Sales', 'Export_Sales', 'money'),
                    self::col('discount', 'Discount', 'Discount', 'money'),
                    self::col('taxable_amount', 'Taxable', 'Taxable_Amount', 'money'),
                    self::col('vat_amount', 'VAT', 'VAT_Amount', 'money'),
                    self::col('capital_amount', 'Capital', 'Capital_Amount', 'money'),
                    self::col('round_off', 'Round Off', 'Round_Off', 'money'),
                    self::col('total', 'Total', 'Total', 'money'),
                ],
            ],
            self::PURCHASE_VAT_BOOK => [
                'title' => 'Purchase Book (VAT)',
                'root' => 'PurchaseBook',
                'row' => 'Bill',
                'columns' => [
                    self::col('sn', 'S.N.', 'SN', 'text'),
                    self::col('date', 'Date', 'Date', 'date'),
                    self::col('bill_number', 'Bill No.', 'Bill_No', 'text'),
                    self::col('supplier', 'Supplier', 'Supplier_Name', 'text'),
                    self::col('supplier_pan', 'Supplier PAN', 'Supplier_PAN', 'text'),
                    self::col('entry', 'Entry', 'Entry', 'entry'),
                    self::col('subtotal', 'Total Purchase', 'Total_Purchase', 'money'),
                    self::col('nontaxable_amount', 'Non-Taxable', 'Non_Taxable_Purchase', 'money'),
                    self::col('taxable_amount', 'Taxable', 'Taxable_Amount', 'money'),
                    self::col('vat_amount', 'VAT', 'VAT_Amount', 'money'),
                    self::col('capital_amount', 'Capital', 'Capital_Amount', 'money'),
                    self::col('fixed_asset_vat_amount', 'Fixed Asset VAT', 'Fixed_Asset_VAT', 'money'),
                    self::col('tds_amount', 'TDS', 'TDS_Amount', 'money'),
                    self::col('round_off', 'Round Off', 'Round_Off', 'money'),
                    self::col('total', 'Total', 'Total', 'money'),
                ],
            ],
            self::SALES_RETURN_REGISTER => [
                'title' => 'Sales Return Register (Credit Notes)',
                'root' => 'SalesReturnRegister',
                'row' => 'CreditNote',
                'columns' => [
                    self::col('sn', 'S.N.', 'SN', 'text'),
                    self::col('date', 'Date', 'Date', 'date'),
                    self::col('credit_note_number', 'Credit Note No.', 'Credit_Note_No', 'text'),
                    self::col('invoice_number', 'Invoice No.', 'Invoice_No', 'text'),
                    self::col('buyer_name', 'Buyer', 'Buyer_Name', 'text'),
                    self::col('buyer_pan', 'Buyer PAN', 'Buyer_PAN', 'text'),
                    self::col('entry', 'Entry', 'Entry', 'entry'),
                    self::col('subtotal', 'Total Return', 'Total_Return', 'money'),
                    self::col('nontaxable_amount', 'Non-Taxable', 'Non_Taxable_Return', 'money'),
                    self::col('export_amount', 'Export', 'Export_Return', 'money'),
                    self::col('taxable_amount', 'Taxable', 'Taxable_Amount', 'money'),
                    self::col('vat_amount', 'VAT', 'VAT_Amount', 'money'),
                    self::col('tds_amount', 'TDS', 'TDS_Amount', 'money'),
                    self::col('round_off', 'Round Off', 'Round_Off', 'money'),
                    self::col('total', 'Total', 'Total', 'money'),
                ],
            ],
            self::PURCHASE_RETURN_REGISTER => [
                'title' => 'Purchase Return Register (Debit Notes)',
                'root' => 'PurchaseReturnRegister',
                'row' => 'DebitNote',
                'columns' => [
                    self::col('sn', 'S.N.', 'SN', 'text'),
                    self::col('date', 'Date', 'Date', 'date'),
                    self::col('debit_note_number', 'Debit Note No.', 'Debit_Note_No', 'text'),
                    self::col('bill_number', 'Bill No.', 'Bill_No', 'text'),
                    self::col('supplier', 'Supplier', 'Supplier_Name', 'text'),
                    self::col('supplier_pan', 'Supplier PAN', 'Supplier_PAN', 'text'),
                    self::col('entry', 'Entry', 'Entry', 'entry'),
                    self::col('subtotal', 'Total Return', 'Total_Return', 'money'),
                    self::col('nontaxable_amount', 'Non-Taxable', 'Non_Taxable_Return', 'money'),
                    self::col('taxable_amount', 'Taxable', 'Taxable_Amount', 'money'),
                    self::col('vat_amount', 'VAT', 'VAT_Amount', 'money'),
                    self::col('tds_amount', 'TDS', 'TDS_Amount', 'money'),
                    self::col('round_off', 'Round Off', 'Round_Off', 'money'),
                    self::col('total', 'Total', 'Total', 'money'),
                ],
            ],
            default => throw new InvalidArgumentException("Unknown tax book [{$slug}]."),
        };
    }

    /**
     * @return array{key: string, label: string, element: string, type: string}
     */
    private static function col(string $key, string $label, string $element, string $type): array
    {
        return ['key' => $key, 'label' => $label, 'element' => $element, 'type' => $type];
    }
}
