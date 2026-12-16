<?php

namespace App\Exports;

use App\Support\Money\Money;
use App\Support\NepaliCalendar;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The abbreviated invoice day summary as an Excel sheet: the same rows and
 * totals as the page, plus a trailing Total row.
 *
 * Money cells follow SalesVatBookExport: a real number with a 2-decimal
 * display format, converted with `Money::toFloat()` at the cell boundary only.
 */
class AbbreviatedSalesSummaryExport implements FromCollection, ShouldAutoSize, WithColumnFormatting, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles
{
    /**
     * How the figures are counted, as on the page and PDF. Short lines, each
     * merged across the table so auto-sizing does not widen the Date column.
     */
    private const NOTES = [
        'A bill counts on the day it was issued; a cancellation comes out as a negative on the day it was cancelled.',
        'Sales returns and credit notes are not deducted.',
        'First and last bill # are the lowest and highest issued that day, so a range can have gaps.',
    ];

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, string|int>  $totals
     * @param  bool  $withBranch  Some rows are split by a branch bill series: a trailing Branch column.
     * @param  string|null  $branchLabel  BranchFilter::label() in a multi-branch tenant, else null (no extra heading row)
     * @param  string  $from  Period start (AD, Y-m-d)
     * @param  string  $to  Period end (AD, Y-m-d)
     */
    public function __construct(
        private readonly Collection $rows,
        private readonly array $totals,
        private readonly bool $withBranch,
        private readonly ?string $branchLabel,
        private readonly string $from,
        private readonly string $to,
    ) {}

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function collection(): Collection
    {
        return $this->rows->values()->push([
            ...$this->totals,
            'date' => null,
            'first_number' => null,
            'last_number' => null,
        ]);
    }

    /**
     * @return list<list<string>>
     */
    public function headings(): array
    {
        $headings = ['Date (BS)', 'Date (AD)', 'First Bill #', 'Last Bill #', 'Bills', 'Cancelled', 'Non-Taxable', 'Taxable', 'VAT', 'Round Off', 'Total'];

        $headings = $this->withBranch ? [...$headings, 'Branch'] : $headings;

        $rows = [
            ['Abbreviated Invoice Day Summary'],
            ['Period: BS '.NepaliCalendar::formatBs($this->from).' to '.NepaliCalendar::formatBs($this->to)." (AD {$this->from} to {$this->to})"],
        ];

        if ($this->branchLabel !== null) {
            $rows[] = [$this->branchLabel];
        }

        return [...$rows, ...array_map(fn (string $note): array => [$note], self::NOTES), [''], $headings];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $headerRow = count($this->headings());

        // The notes sit directly above the blank row that precedes the header.
        for ($row = $headerRow - count(self::NOTES) - 1; $row < $headerRow - 1; $row++) {
            $sheet->mergeCells("A{$row}:K{$row}");
        }

        return [
            1 => ['font' => ['bold' => true, 'size' => 13]],
            $headerRow => ['font' => ['bold' => true]],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return [
            'G' => NumberFormat::FORMAT_NUMBER_00,
            'H' => NumberFormat::FORMAT_NUMBER_00,
            'I' => NumberFormat::FORMAT_NUMBER_00,
            'J' => NumberFormat::FORMAT_NUMBER_00,
            'K' => NumberFormat::FORMAT_NUMBER_00,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, string|int|float|null>
     */
    public function map($row): array
    {
        return [
            $row['date'] === null ? 'Total' : NepaliCalendar::formatBs($row['date']),
            $row['date'] ?? '',
            $row['first_number'] ?? '',
            $row['last_number'] ?? '',
            $row['bill_count'],
            $row['cancelled_count'],
            Money::of($row['nontaxable_amount'])->toFloat(),
            Money::of($row['taxable_amount'])->toFloat(),
            Money::of($row['vat_amount'])->toFloat(),
            Money::of($row['round_off'])->toFloat(),
            Money::of($row['total'])->toFloat(),
            ...($this->withBranch ? [$row['branch'] ?? ''] : []),
        ];
    }
}
