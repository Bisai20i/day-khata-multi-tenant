<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Invoices corrected or cancelled by credit note (IRD Phase 3, T-B4), one row
 * per posted credit note, in exactly the shape
 * CorrectedInvoicesReportController builds for the page and the PDF.
 *
 * $showBranch adds a Branch column after the credit note columns, only for a
 * multi-branch company viewed as "All branches"
 * (BranchListFilter::columnVisible()). Amounts are exact decimal strings,
 * never computed on here. Free-text cells are guarded against spreadsheet
 * formula injection.
 */
class CorrectedInvoicesExport implements FromCollection, WithHeadings, WithMapping
{
    /**
     * @param  array<int, array{original_id: int, original_invoice: string, original_date: string, buyer: ?string, original_total: string, kind: string, credit_note_number: string, credit_note_date: string, credit_note_total: string, reason: ?string, done_by: ?string, done_at: ?string, replacement_invoice: ?string, replacement_date: ?string, replacement_total: ?string, branch?: ?array{id: int, name: string}}>  $rows
     */
    public function __construct(private readonly array $rows, private readonly bool $showBranch = false) {}

    public function collection(): Collection
    {
        return collect($this->rows);
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'Original Invoice',
            'Invoice Date',
            'Buyer',
            'Invoice Total',
            'Type',
            'Credit Note',
            'Credit Note Date',
            'Credit Note Total',
            'Reason',
            'Done By',
            'Done At',
            'Replacement Invoice',
            'Replacement Date',
            'Replacement Total',
            ...($this->showBranch ? ['Branch'] : []),
        ];
    }

    /**
     * @param  array{original_id: int, original_invoice: string, original_date: string, buyer: ?string, original_total: string, kind: string, credit_note_number: string, credit_note_date: string, credit_note_total: string, reason: ?string, done_by: ?string, done_at: ?string, replacement_invoice: ?string, replacement_date: ?string, replacement_total: ?string, branch?: ?array{id: int, name: string}}  $row
     * @return array<int, string>
     */
    public function map($row): array
    {
        return [
            self::cellSafe($row['original_invoice']),
            $row['original_date'],
            self::cellSafe($row['buyer'] ?? ''),
            $row['original_total'],
            self::kindLabel($row['kind']),
            self::cellSafe($row['credit_note_number']),
            $row['credit_note_date'],
            $row['credit_note_total'],
            self::cellSafe($row['reason'] ?? ''),
            self::cellSafe($row['done_by'] ?? ''),
            $row['done_at'] ?? '',
            self::cellSafe($row['replacement_invoice'] ?? ''),
            $row['replacement_date'] ?? '',
            $row['replacement_total'] ?? '',
            ...($this->showBranch ? [self::cellSafe($row['branch']['name'] ?? '')] : []),
        ];
    }

    public static function kindLabel(string $kind): string
    {
        return $kind === 'cancellation' ? 'Cancellation' : 'Correction';
    }

    /**
     * A user-typed value starting with a formula character would be written
     * as a formula by the default value binder; a leading space keeps it text.
     * Excel also refuses a cell longer than 32767 characters.
     */
    private static function cellSafe(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $value = ' '.$value;
        }

        return mb_strlen($value) > 32000 ? mb_substr($value, 0, 32000).'…' : $value;
    }
}
