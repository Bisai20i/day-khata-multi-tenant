<?php

namespace App\Exports;

use App\Support\Money\Money;
use App\Support\NepaliCalendar;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The Sales Register as a real .xlsx, built from the same rows the
 * Sales Register screen renders (see SalesPurchaseRegisterExportController), so the
 * sheet and the screen can never disagree. Cancelled invoices are listed
 * with their Cancelled status for the audit trail, but the Total row covers
 * posted invoices only - exactly as on screen.
 *
 * Money cells are real numbers with a 2-decimal format - `Money::toFloat()`
 * at the cell boundary and nowhere else (C1).
 */
class SalesRegisterExport implements FromCollection, WithColumnFormatting, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles
{
    private const INVOICE_TYPE_LABELS = ['full' => 'Full', 'abbreviated' => 'Abbreviated', 'pan' => 'PAN'];

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, string|int>  $totals  Posted-only totals
     * @param  bool  $withBranch  Multi-branch tenant: a trailing Branch column from each row's `branch`.
     * @param  string|null  $branchLabel  BranchFilter::label() in a multi-branch tenant, else null
     * @param  string|null  $from  Period start (AD, Y-m-d); null omits the period heading row
     * @param  string|null  $to  Period end (AD, Y-m-d)
     */
    public function __construct(
        private readonly Collection $rows,
        private readonly array $totals,
        private readonly bool $withBranch = false,
        private readonly ?string $branchLabel = null,
        private readonly ?string $from = null,
        private readonly ?string $to = null,
    ) {}

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function collection(): Collection
    {
        return $this->rows->values()->push([
            'sn' => null,
            'date' => null,
            'invoice_number' => null,
            'chalani_number' => null,
            'invoice_type' => null,
            'customer' => 'Total (posted only)',
            'subtotal' => $this->totals['subtotal'] ?? '0.00',
            'nontaxable_amount' => $this->totals['nontaxable_amount'] ?? '0.00',
            'taxable_amount' => $this->totals['taxable_amount'] ?? '0.00',
            'vat_amount' => $this->totals['vat_amount'] ?? '0.00',
            'round_off' => $this->totals['round_off'] ?? '0.00',
            'total' => $this->totals['total'] ?? '0.00',
            'payment_mode' => null,
            'status' => null,
            'branch' => null,
        ]);
    }

    /**
     * @return list<list<string>>
     */
    public function headings(): array
    {
        $headings = ['SN', 'Date (BS)', 'Date (AD)', 'Invoice #', 'Chalani No', 'Type', 'Customer', 'Sub Total', 'Non-Taxable', 'Taxable', 'VAT', 'Round Off', 'Total', 'Payment', 'Status'];

        $headings = $this->withBranch ? [...$headings, 'Branch'] : $headings;

        $rows = [['Sales Register']];

        if ($this->from !== null && $this->to !== null) {
            $rows[] = ['Period: BS '.NepaliCalendar::formatBs($this->from).' to '.NepaliCalendar::formatBs($this->to)." (AD {$this->from} to {$this->to})"];
        }

        if ($this->branchLabel !== null) {
            $rows[] = [$this->branchLabel];
        }

        return [...$rows, [''], $headings];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true, 'size' => 13]],
            count($this->headings()) => ['font' => ['bold' => true]],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return [
            'H' => NumberFormat::FORMAT_NUMBER_00,
            'I' => NumberFormat::FORMAT_NUMBER_00,
            'J' => NumberFormat::FORMAT_NUMBER_00,
            'K' => NumberFormat::FORMAT_NUMBER_00,
            'L' => NumberFormat::FORMAT_NUMBER_00,
            'M' => NumberFormat::FORMAT_NUMBER_00,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, string|int|float|null>
     */
    public function map($row): array
    {
        return [
            $row['sn'],
            $row['date'] === null ? '' : NepaliCalendar::formatBs($row['date']),
            $row['date'] ?? '',
            $row['invoice_number'] ?? '',
            $row['chalani_number'] ?? '',
            $row['invoice_type'] === null ? '' : (self::INVOICE_TYPE_LABELS[$row['invoice_type']] ?? $row['invoice_type']),
            $row['customer'] ?? '',
            Money::of($row['subtotal'] ?? '0')->toFloat(),
            Money::of($row['nontaxable_amount'] ?? '0')->toFloat(),
            Money::of($row['taxable_amount'] ?? '0')->toFloat(),
            Money::of($row['vat_amount'] ?? '0')->toFloat(),
            Money::of($row['round_off'] ?? '0')->toFloat(),
            Money::of($row['total'] ?? '0')->toFloat(),
            $row['payment_mode'] === null ? '' : ucfirst((string) $row['payment_mode']),
            $row['status'] === null ? '' : ($row['status'] === 'cancelled' ? 'Cancelled' : 'Posted'),
            ...($this->withBranch ? [$row['branch'] ?? ''] : []),
        ];
    }
}
