<?php

namespace App\Exports;

use App\Support\Money\Money;
use DateTimeInterface;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The IRD Schedule 5 "master bill" report (e-billing rule 6(ङ), T-F1) as an
 * Excel sheet: one row per issued invoice and credit note, in the IRD column
 * order, followed by separate invoice and credit-note totals.
 *
 * `$report` is the Schedule5Report payload: `rows` (decimal-string money,
 * real booleans), `totals` (`invoices`, `credit_notes`, `inactive_count`) and
 * `filters`. The totals are taken exactly as supplied (the report has already
 * limited them to active rows); nothing is re-added here.
 *
 * Money cells follow SalesVatBookExport: a real number with a 2-decimal
 * display format so Excel can sum and filter it, converted with
 * `Money::toFloat()` at that cell boundary only and never computed on (C1).
 * Inactive bills stay in the sheet (never removed) and are flagged by the
 * "Is Bill Active" = No and "Inactive Reason" columns plus a muted,
 * struck-through row.
 */
class Schedule5Export implements FromArray, ShouldAutoSize, WithColumnFormatting, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles
{
    /**
     * The sheet columns, in IRD order, then the extra columns. Column A..Z.
     *
     * @var list<string>
     */
    public const HEADINGS = [
        'Fiscal Year', 'Bill No', 'Customer Name', 'Customer PAN', 'Bill Date (BS)',
        'Amount', 'Discount', 'Taxable Amount', 'Tax Amount', 'Total Amount',
        'Sync with IRD', 'Is Bill Printed', 'Is Bill Active', 'Printed Time',
        'Entered By', 'Printed By', 'Is Realtime', 'Payment Method',
        'VAT Refund Amount', 'Transaction ID',
        'Document Type', 'Ref Bill No', 'Non-Taxable', 'Export', 'Inactive Reason', 'Bill Date (AD)',
    ];

    private const TOTAL_KEYS = ['amount', 'discount', 'taxable_amount', 'non_taxable_amount', 'export_amount', 'tax_amount', 'total_amount', 'vat_refund_amount'];

    /**
     * @var list<array<string, mixed>>
     */
    private readonly array $rows;

    /**
     * @var array<string, mixed>
     */
    private readonly array $totals;

    /**
     * @var array<string, mixed>
     */
    private readonly array $filters;

    /**
     * @param  array{rows?: list<array<string, mixed>>, totals?: array<string, mixed>, filters?: array<string, mixed>}  $report
     */
    public function __construct(array $report)
    {
        $this->rows = array_values($report['rows'] ?? []);
        $this->totals = $report['totals'] ?? [];
        $this->filters = $report['filters'] ?? [];
    }

    /**
     * Bill rows followed by a blank spacer and the two totals rows. Totals
     * rows carry a `_total` label and are mapped by the same map() below.
     *
     * @return list<array<string, mixed>>
     */
    public function array(): array
    {
        $invoices = $this->totals['invoices'] ?? [];
        $creditNotes = $this->totals['credit_notes'] ?? [];

        return [
            ...$this->rows,
            ['_blank' => true],
            ['_total' => 'Total - Invoices (active only)', ...$this->totalCells($invoices)],
            ['_total' => 'Total - Credit Notes (active only)', ...$this->totalCells($creditNotes)],
            ['_total' => 'Inactive bills (excluded from totals)', '_count' => (int) ($this->totals['inactive_count'] ?? 0)],
        ];
    }

    /**
     * Title, filter summary and a blank spacer above the column headings.
     *
     * @return list<list<string>>
     */
    public function headings(): array
    {
        $rows = [['IRD Schedule 5 - Master Bill Report']];

        $summary = self::filterSummary($this->filters);

        if ($summary !== []) {
            $rows[] = [implode(' | ', $summary)];
        }

        return [...$rows, [''], self::HEADINGS];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $headerRow = count($this->headings());

        $styles = [
            1 => ['font' => ['bold' => true, 'size' => 13]],
            $headerRow => ['font' => ['bold' => true]],
        ];

        $lastColumn = 'Z';

        // Merge the title and filter lines so ShouldAutoSize does not widen
        // column A to fit them (merged cells are skipped when sizing).
        $sheet->mergeCells("A1:{$lastColumn}1");

        if ($headerRow > 3) {
            $sheet->mergeCells("A2:{$lastColumn}2");
        }

        foreach ($this->rows as $index => $row) {
            if (($row['is_bill_active'] ?? true) === false) {
                $line = $headerRow + 1 + $index;
                $styles["A{$line}:{$lastColumn}{$line}"] = [
                    'font' => ['color' => ['rgb' => '888888'], 'strikethrough' => true],
                ];
            }
        }

        $totalsStart = $headerRow + count($this->rows) + 2;

        foreach ([0, 1, 2] as $offset) {
            $styles['A'.($totalsStart + $offset).':'.$lastColumn.($totalsStart + $offset)] = ['font' => ['bold' => true]];
        }

        return $styles;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return [
            'F' => NumberFormat::FORMAT_NUMBER_00,
            'G' => NumberFormat::FORMAT_NUMBER_00,
            'H' => NumberFormat::FORMAT_NUMBER_00,
            'I' => NumberFormat::FORMAT_NUMBER_00,
            'J' => NumberFormat::FORMAT_NUMBER_00,
            'S' => NumberFormat::FORMAT_NUMBER_00,
            'W' => NumberFormat::FORMAT_NUMBER_00,
            'X' => NumberFormat::FORMAT_NUMBER_00,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, string|int|float|null>
     */
    public function map($row): array
    {
        if (isset($row['_blank'])) {
            return array_fill(0, count(self::HEADINGS), '');
        }

        if (isset($row['_total'])) {
            return $this->mapTotalsRow($row);
        }

        return [
            $row['fiscal_year_bs'] ?? '',
            $row['bill_no'] ?? '',
            $row['customer_name'] ?? '',
            $row['customer_pan'] ?? '',
            $row['bill_date_bs'] ?? '',
            self::money($row['amount'] ?? null),
            self::money($row['discount'] ?? null),
            self::money($row['taxable_amount'] ?? null),
            self::money($row['tax_amount'] ?? null),
            self::money($row['total_amount'] ?? null),
            self::yesNo($row['sync_with_ird'] ?? null),
            self::yesNo($row['is_bill_printed'] ?? null),
            self::yesNo($row['is_bill_active'] ?? null),
            self::timestamp($row['printed_time'] ?? null),
            $row['entered_by_name'] ?? '',
            $row['printed_by_name'] ?? '',
            self::yesNo($row['is_realtime'] ?? null),
            $row['payment_method'] ?? '',
            self::money($row['vat_refund_amount'] ?? null),
            $row['transaction_id'] ?? '',
            self::documentTypeLabel($row['document_type'] ?? null),
            $row['ref_bill_no'] ?? '',
            self::money($row['non_taxable_amount'] ?? null),
            self::money($row['export_amount'] ?? null),
            self::inactiveReasonLabel($row['inactive_reason'] ?? null),
            $row['bill_date'] ?? '',
        ];
    }

    /**
     * Totals land under their own columns; the label sits in "Customer Name"
     * and the document count in "Bill No".
     *
     * @param  array<string, mixed>  $row
     * @return array<int, string|int|float|null>
     */
    private function mapTotalsRow(array $row): array
    {
        $cells = array_fill(0, count(self::HEADINGS), '');
        $cells[1] = $row['_count'] ?? (isset($row['count']) ? (int) $row['count'] : '');
        $cells[2] = $row['_total'];

        $positions = [
            'amount' => 5, 'discount' => 6, 'taxable_amount' => 7, 'tax_amount' => 8,
            'total_amount' => 9, 'vat_refund_amount' => 18, 'non_taxable_amount' => 22, 'export_amount' => 23,
        ];

        foreach ($positions as $key => $position) {
            if (array_key_exists($key, $row)) {
                $cells[$position] = self::money($row[$key]);
            }
        }

        return $cells;
    }

    /**
     * @param  array<string, mixed>  $totals
     * @return array<string, mixed>
     */
    private function totalCells(array $totals): array
    {
        $cells = ['count' => (int) ($totals['count'] ?? 0)];

        foreach (self::TOTAL_KEYS as $key) {
            $cells[$key] = $totals[$key] ?? '0.00';
        }

        return $cells;
    }

    /**
     * The one numeric boundary: an exact decimal string becomes a cell number.
     */
    private static function money(mixed $value): float
    {
        return Money::of($value ?? '0')->toFloat();
    }

    /**
     * Human-readable filter summary lines shared by the Excel title block and
     * the PDF header. Empty/absent filters are omitted.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    public static function filterSummary(array $filters): array
    {
        $lines = [];

        $from = trim((string) ($filters['from'] ?? ''));
        $to = trim((string) ($filters['to'] ?? ''));

        if ($from !== '' || $to !== '') {
            $lines[] = 'Period (AD): '.($from !== '' ? $from : '...').' to '.($to !== '' ? $to : '...');
        }

        // Label only: a raw id means nothing to the reader, and the PDF layout
        // already prints the fiscal year name from the controller.
        $fiscalYear = $filters['fiscal_year_label'] ?? null;

        if ($fiscalYear !== null && $fiscalYear !== '') {
            $lines[] = 'Fiscal year: '.$fiscalYear;
        }

        foreach (['document_type' => 'Document', 'status' => 'Status', 'sync' => 'Sync'] as $key => $label) {
            $value = trim((string) ($filters[$key] ?? ''));

            if ($value !== '' && $value !== 'all') {
                $lines[] = $label.': '.ucfirst(str_replace('_', ' ', $value));
            }
        }

        $search = trim((string) ($filters['search'] ?? ''));

        if ($search !== '') {
            $lines[] = 'Search: '.$search;
        }

        return $lines;
    }

    public static function yesNo(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        return $value ? 'Yes' : 'No';
    }

    public static function timestamp(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : (string) $value;
    }

    public static function documentTypeLabel(mixed $type): string
    {
        return match ($type) {
            'invoice' => 'Invoice',
            'credit_note' => 'Credit Note',
            null, '' => '',
            default => ucfirst(str_replace('_', ' ', (string) $type)),
        };
    }

    public static function inactiveReasonLabel(mixed $reason): string
    {
        if ($reason === null || $reason === '') {
            return '';
        }

        return ucfirst(str_replace('_', ' ', (string) $reason));
    }
}
