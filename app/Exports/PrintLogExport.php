<?php

namespace App\Exports;

use App\Models\PrintLog;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * The print log as a spreadsheet (ird.md T-D3), the same columns as the
 * Print Log page. Reads the already filtered, branch-limited and ordered
 * query in chunks (FromQuery, like ActivityLogExport) so a long log never
 * has to fit in memory. The row shape comes from
 * PrintLogReportController::row(), passed in as $rowMapper, so the page,
 * the PDF and this sheet can never disagree on a document's label or number.
 */
class PrintLogExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping
{
    /**
     * @param  Builder<PrintLog>  $query  Filtered, branch-limited and ordered.
     * @param  Closure(PrintLog): array{printed_at_bs: string, printed_at_ad: ?string, document_type: string, document_number: string, copy_number: int, is_copy: bool, printed_by: ?string, method: ?string}  $rowMapper
     */
    public function __construct(
        private readonly Builder $query,
        private readonly Closure $rowMapper,
    ) {}

    /**
     * @return Builder<PrintLog>
     */
    public function query(): Builder
    {
        return $this->query;
    }

    public function chunkSize(): int
    {
        return 1000;
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return ['Printed (BS)', 'Printed (AD)', 'Document', 'Number', 'Copy', 'Printed by', 'Method'];
    }

    /**
     * @param  PrintLog  $log
     * @return array<int, string|int>
     */
    public function map($log): array
    {
        $row = ($this->rowMapper)($log);

        return [
            $row['printed_at_bs'],
            $row['printed_at_ad'] ?? '',
            $row['document_type'],
            $row['document_number'],
            self::copyLabel($row['copy_number']),
            $row['printed_by'] ?? 'System',
            $row['method'] ?? '',
        ];
    }

    /**
     * "Original" for the first print, "Copy of Original - N" after it, the
     * wording the page badge and the printed copies use.
     */
    public static function copyLabel(int $copyNumber): string
    {
        return $copyNumber > 1 ? 'Copy of Original - '.($copyNumber - 1) : 'Original';
    }
}
