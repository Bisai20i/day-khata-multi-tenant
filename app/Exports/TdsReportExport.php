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
 * Mirrors TdsReportController::index()'s own Inertia payload exactly: the
 * same event rows (the caller has already applied from/to/store/branch), the
 * sales rows (TDS receivable) first and the purchase rows (TDS payable)
 * after them, each section closed by its own total row. The two sides are
 * never netted into one figure.
 *
 * Every monetary cell is a real number with a 2-decimal display format so
 * Excel can sum and filter it. `Money::toFloat()` is used at exactly that
 * boundary and nowhere else (C1): the values are the already-final amounts,
 * so no arithmetic ever happens on the float.
 */
class TdsReportExport implements FromCollection, WithColumnFormatting, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles
{
    private const SALES_SECTION = 'Sales (TDS receivable)';

    private const PURCHASES_SECTION = 'Purchases (TDS payable)';

    private const ENTRY_LABELS = [
        'invoice' => 'Invoice',
        'credit_note' => 'Credit note',
        'debit_note' => 'Debit note',
        'cancelled' => 'Cancelled',
        'credit_note_cancelled' => 'Credit note cancelled',
        'debit_note_cancelled' => 'Debit note cancelled',
    ];

    /**
     * @param  Collection<int, array<string, mixed>>  $sales
     * @param  Collection<int, array<string, mixed>>  $purchases
     * @param  bool  $withBranch  Multi-branch tenant (BR14): a trailing Branch column from each row's `branch`.
     * @param  string|null  $branchLabel  BranchFilter::label() in a multi-branch tenant, else null (no extra heading row)
     * @param  string|null  $storeLabel  The applied store filter's name, null for all stores
     * @param  string|null  $from  Period start (AD, Y-m-d) for the period heading row; null omits that row
     * @param  string|null  $to  Period end (AD, Y-m-d)
     */
    public function __construct(
        private readonly Collection $sales,
        private readonly Collection $purchases,
        private readonly string $salesTotal,
        private readonly string $purchasesTotal,
        private readonly bool $withBranch = false,
        private readonly ?string $branchLabel = null,
        private readonly ?string $storeLabel = null,
        private readonly ?string $from = null,
        private readonly ?string $to = null,
    ) {}

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function collection(): Collection
    {
        return $this->section(self::SALES_SECTION, $this->sales, $this->salesTotal)
            ->concat($this->section(self::PURCHASES_SECTION, $this->purchases, $this->purchasesTotal))
            ->values();
    }

    /**
     * @return list<list<string>>
     */
    public function headings(): array
    {
        $headings = ['SN', 'Section', 'Date (BS)', 'Date (AD)', 'Document #', 'Party', 'Entry', 'Gross Total', 'TDS Rate', 'TDS Amount', 'TDS Account'];

        $headings = $this->withBranch ? [...$headings, 'Branch'] : $headings;

        $rows = [['TDS Report']];

        if ($this->from !== null && $this->to !== null) {
            $rows[] = ['Period: BS '.NepaliCalendar::formatBs($this->from).' to '.NepaliCalendar::formatBs($this->to)." (AD {$this->from} to {$this->to})"];
        }

        if ($this->storeLabel !== null) {
            $rows[] = ['Store: '.$this->storeLabel];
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
            'J' => NumberFormat::FORMAT_NUMBER_00,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, string|int|float|null>
     */
    public function map($row): array
    {
        $isTotal = $row['is_total'];

        return [
            $row['sn'],
            $row['section'],
            $row['date'] === null ? '' : NepaliCalendar::formatBs($row['date']),
            $row['date'] ?? '',
            $row['document_number'] ?? '',
            $row['party'] ?? '',
            $isTotal ? '' : (self::ENTRY_LABELS[$row['entry']] ?? $row['entry']),
            $isTotal ? '' : Money::of($row['base_total'])->toFloat(),
            ($row['tds_rate'] ?? null) === null ? '' : $row['tds_rate'].'%',
            Money::of($row['tds_amount'])->toFloat(),
            $row['tds_account'] ?? '',
            ...($this->withBranch ? [$row['branch'] ?? ''] : []),
        ];
    }

    /**
     * One section's numbered event rows followed by its total row.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function section(string $label, Collection $rows, string $total): Collection
    {
        $serial = 0;

        return $rows
            ->values()
            ->map(fn (array $row) => [
                ...$row,
                'is_total' => false,
                'sn' => ++$serial,
                'section' => $label,
            ])
            ->push([
                'is_total' => true,
                'sn' => null,
                'section' => $label,
                'date' => null,
                'document_number' => 'Total',
                'party' => null,
                'tds_account' => null,
                'tds_rate' => null,
                'tds_amount' => $total,
            ]);
    }
}
