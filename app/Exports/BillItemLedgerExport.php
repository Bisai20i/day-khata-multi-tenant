<?php

namespace App\Exports;

use App\Support\Money\Money;
use App\Support\Money\Quantity;
use App\Support\NepaliCalendar;
use Generator;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * The Sales Ledger / Purchase Ledger download: one spreadsheet row per item
 * line with the bill's own fields repeated, so the sheet can be filtered and
 * pivoted. Bill-level round off and grand total appear only in the closing
 * rows, never on line rows, so summing a column never double counts. A bill
 * without lines still gets one row.
 *
 * `$bills` may be a generator: it is consumed exactly once, in collection()
 * for the xlsx or in writeCsv() for the CSV.
 * Numbers become real numeric cells through `toFloat()` at that cell boundary
 * only (C1).
 */
class BillItemLedgerExport extends DefaultValueBinder implements FromCollection, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithHeadings, WithStrictNullComparison, WithStyles
{
    private const QUANTITY_FORMAT = '0.00##';

    private const RATE_FORMAT = '0.00##';

    private int $lineRowCount = 0;

    /**
     * @param  string  $ledger  'sales-ledger' or 'purchase-ledger'
     * @param  iterable<array<string, mixed>>  $bills  Whole bills with their `lines`
     * @param  array{count: int, vat_amount: string, discount_amount: string, items_total: string, round_off: string, total: string}  $totals  Cover the whole filtered set
     * @param  string  $from  Start date (AD, Y-m-d)
     * @param  string  $to  End date (AD, Y-m-d)
     * @param  bool  $showBranch  Multi-branch company: add the Branch column
     * @param  string|null  $branchLabel  BranchFilter::label(), else null (no preamble row)
     * @param  list<string>  $filterLabels  Applied filters, one preamble row each
     */
    public function __construct(
        private readonly string $ledger,
        private readonly iterable $bills,
        private readonly array $totals,
        private readonly string $from,
        private readonly string $to,
        private readonly bool $showBranch = false,
        private readonly ?string $branchLabel = null,
        private readonly array $filterLabels = [],
    ) {}

    /**
     * Every string is stored as text: party, item and bill number text can then
     * neither become a formula nor lose leading zeros. Numbers reach the sheet
     * as int or float and stay numeric.
     */
    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    /**
     * Writes the same sheet as CSV, one row at a time, so a file of any size
     * needs no more memory than a chunk of bills. CSV carries no cell types,
     * so text a spreadsheet would run as a formula on opening is prefixed
     * with an apostrophe.
     *
     * @param  resource  $handle
     */
    public function writeCsv($handle): void
    {
        // Excel needs the BOM to read Nepali names as UTF-8.
        fwrite($handle, "\xEF\xBB\xBF");

        foreach ([$this->headings(), $this->lineRows(), $this->totalRows()] as $rows) {
            foreach ($rows as $row) {
                fputcsv($handle, array_map(
                    fn (string|int|float $value): string|int|float => is_string($value) && $value !== '-' && preg_match('/^[=+\-@\t\r]/', $value) === 1
                        ? "'".$value
                        : $value,
                    $row,
                ), escape: '');
            }
        }
    }

    /**
     * @return Collection<int, list<string|int|float>>
     */
    public function collection(): Collection
    {
        $rows = collect($this->lineRows());
        $this->lineRowCount = $rows->count();

        return $rows->concat($this->totalRows());
    }

    /**
     * @return Generator<int, list<string|int|float>>
     */
    private function lineRows(): Generator
    {
        foreach ($this->bills as $bill) {
            $billCells = [
                $bill['sn'],
                NepaliCalendar::formatBs($bill['date']),
                $bill['date'],
                ...($this->isPurchase() ? [(string) ($bill['voucher_number'] ?? '')] : []),
                (string) ($bill['bill_number'] ?? ''),
                ...($this->showBranch ? [(string) ($bill['branch'] ?? '')] : []),
                (string) ($bill['party'] ?? ''),
                ucfirst(str_replace('_', ' ', $bill['payment_mode'])),
            ];

            foreach ($bill['lines'] ?: [null] as $line) {
                yield [...$billCells, ...$this->lineCells($line)];
            }
        }
    }

    /**
     * @return list<list<string|int|float>>
     */
    private function totalRows(): array
    {
        $blank = array_fill(0, $this->columnCount(), '');
        $last = $this->columnCount() - 1;

        $total = $blank;
        $total[0] = 'Total';
        $total[1] = $this->totals['count'].' bills';
        $total[$last - 2] = Money::of($this->totals['vat_amount'])->toFloat();
        $total[$last - 1] = Money::of($this->totals['discount_amount'])->toFloat();
        $total[$last] = Money::of($this->totals['items_total'])->toFloat();

        $roundOff = $blank;
        $roundOff[0] = 'Round Off';
        $roundOff[$last] = Money::of($this->totals['round_off'])->toFloat();

        $grandTotal = $blank;
        $grandTotal[0] = 'Grand Total';
        $grandTotal[$last] = Money::of($this->totals['total'])->toFloat();

        return [$blank, $total, $roundOff, $grandTotal];
    }

    /**
     * @return list<list<string>>
     */
    public function headings(): array
    {
        $rows = [
            [$this->isPurchase() ? 'Purchase Ledger' : 'Sales Ledger'],
            ["Period {$this->from} to {$this->to} (AD)"],
        ];

        if ($this->branchLabel !== null) {
            $rows[] = [$this->branchLabel];
        }

        foreach ($this->filterLabels as $label) {
            $rows[] = [$label];
        }

        $rows[] = [''];
        $rows[] = [
            'S.N.', 'Date (BS)', 'Date (AD)',
            ...($this->isPurchase() ? ['Voucher No', 'Party Invoice No'] : ['Bill No']),
            ...($this->showBranch ? ['Branch'] : []),
            $this->isPurchase() ? "Supplier's Name" : "Buyer's Name",
            'Payment', 'Item', 'Qty', 'Free Qty', 'Unit', 'Rate', 'VAT', 'Discount', 'Total',
        ];

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        return [
            $this->letter(6) => self::QUANTITY_FORMAT,
            $this->letter(5) => self::QUANTITY_FORMAT,
            $this->letter(3) => self::RATE_FORMAT,
            $this->letter(2) => NumberFormat::FORMAT_NUMBER_00,
            $this->letter(1) => NumberFormat::FORMAT_NUMBER_00,
            $this->letter(0) => NumberFormat::FORMAT_NUMBER_00,
        ];
    }

    /**
     * Uses the row count remembered by collection(); `$bills` is not read again.
     *
     * @return array<int|string, array<string, mixed>>
     */
    public function styles(Worksheet $sheet): array
    {
        $headingRow = count($this->headings());
        $last = $this->letter(0);

        // Long text lives in merged cells so ShouldAutoSize does not widen column A.
        foreach (range(1, $headingRow - 2) as $row) {
            $sheet->mergeCells("A{$row}:{$last}{$row}");
        }

        $totalRow = $headingRow + $this->lineRowCount + 2;

        return [
            1 => ['font' => ['bold' => true, 'size' => 13]],
            $headingRow => ['font' => ['bold' => true]],
            $totalRow => ['font' => ['bold' => true]],
            $totalRow + 2 => ['font' => ['bold' => true]],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $line  null for a bill with no lines
     * @return list<string|float>
     */
    private function lineCells(?array $line): array
    {
        if ($line === null) {
            return array_fill(0, 8, '');
        }

        return [
            (string) ($line['item'] ?? ''),
            Quantity::of($line['quantity'])->toFloat(),
            Quantity::of($line['bonus_quantity'])->toFloat(),
            (string) ($line['unit'] ?? ''),
            Quantity::of($line['rate'])->toFloat(),
            Money::of($line['vat_amount'])->toFloat(),
            Money::of($line['discount_amount'])->toFloat(),
            Money::of($line['total'])->toFloat(),
        ];
    }

    private function isPurchase(): bool
    {
        return $this->ledger === 'purchase-ledger';
    }

    private function columnCount(): int
    {
        return 14 + ($this->isPurchase() ? 1 : 0) + ($this->showBranch ? 1 : 0);
    }

    /**
     * The column letter counted back from the last one: 0 Total, 1 Discount,
     * 2 VAT, 3 Rate, 5 Free Qty, 6 Qty.
     */
    private function letter(int $fromEnd): string
    {
        return Coordinate::stringFromColumnIndex($this->columnCount() - $fromEnd);
    }
}
