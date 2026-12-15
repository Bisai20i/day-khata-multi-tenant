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
 * Mirrors SalesPurchaseReportController::salesVatBook()'s own Inertia
 * `rows`/`totals` payload exactly - the same filtered rows (the caller has
 * already applied from/to/store_id), including the capital sales and the
 * negative cancellation rows, plus a trailing Total row.
 *
 * Every monetary cell is written as a real number with a 2-decimal display
 * format, never a comma-grouped string, so Excel can sum/sort/filter the
 * column. `Money::toFloat()` is used at exactly that boundary and nowhere
 * else (C1): the values it converts are the already-final stored amounts,
 * so no arithmetic ever happens on the float.
 */
class SalesVatBookExport implements FromCollection, WithColumnFormatting, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles
{
    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, string|int>  $totals
     * @param  bool  $withBranch  Multi-branch tenant (BR14): a trailing Branch column from each row's `branch`.
     * @param  string|null  $branchLabel  BranchFilter::label() in a multi-branch tenant, else null (no extra heading row)
     * @param  string|null  $from  Period start (AD, Y-m-d) for the period heading row; null omits that row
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
            'buyer_name' => 'Total',
            'buyer_pan' => null,
            'invoice_type' => null,
            'entry' => null,
            'subtotal' => $this->totals['subtotal'] ?? '0.00',
            'nontaxable_amount' => $this->totals['nontaxable_amount'],
            'export_amount' => $this->totals['export_amount'] ?? '0.00',
            'discount' => $this->totals['discount'] ?? '0.00',
            'taxable_amount' => $this->totals['taxable_amount'],
            'vat_amount' => $this->totals['vat_amount'],
            'capital_amount' => $this->totals['capital_amount'],
            'round_off' => $this->totals['round_off'] ?? '0.00',
            'total' => $this->totals['total'],
        ]);
    }

    /**
     * Title, period and (multi-branch) branch label rows and a blank
     * spacer above the column headings; the columns themselves are unchanged.
     *
     * @return list<list<string>>
     */
    public function headings(): array
    {
        $headings = ['SN', 'Date (BS)', 'Date (AD)', 'Invoice #', 'Buyer', 'Buyer PAN', 'Type', 'Entry', 'Sub Total', 'Non-Taxable', 'Export Sales', 'Discount', 'Taxable', 'VAT', 'Capital', 'Round Off', 'Total'];

        $headings = $this->withBranch ? [...$headings, 'Branch'] : $headings;

        $rows = [['Sales VAT Book']];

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
            'I' => NumberFormat::FORMAT_NUMBER_00,
            'J' => NumberFormat::FORMAT_NUMBER_00,
            'K' => NumberFormat::FORMAT_NUMBER_00,
            'L' => NumberFormat::FORMAT_NUMBER_00,
            'M' => NumberFormat::FORMAT_NUMBER_00,
            'N' => NumberFormat::FORMAT_NUMBER_00,
            'O' => NumberFormat::FORMAT_NUMBER_00,
            'P' => NumberFormat::FORMAT_NUMBER_00,
            'Q' => NumberFormat::FORMAT_NUMBER_00,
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
            $row['buyer_name'] ?? '',
            $row['buyer_pan'] ?? '',
            $row['invoice_type'] ?? '',
            $row['entry'] ?? '',
            Money::of($row['subtotal'] ?? '0')->toFloat(),
            Money::of($row['nontaxable_amount'])->toFloat(),
            Money::of($row['export_amount'] ?? '0')->toFloat(),
            Money::of($row['discount'] ?? '0')->toFloat(),
            Money::of($row['taxable_amount'])->toFloat(),
            Money::of($row['vat_amount'])->toFloat(),
            Money::of($row['capital_amount'])->toFloat(),
            Money::of($row['round_off'] ?? '0')->toFloat(),
            Money::of($row['total'])->toFloat(),
            ...($this->withBranch ? [$row['branch'] ?? ''] : []),
        ];
    }
}
