<?php

namespace App\Exports;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithCustomChunkSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * The audit trail as a spreadsheet (IRD Phase 2, T-L6). Reads the filtered
 * activity-log query in chunks (FromQuery) so an unbounded log never has to
 * fit in memory; the PDF view shares columnValues() so both outputs show the
 * same text per row.
 */
class ActivityLogExport implements FromQuery, WithCustomChunkSize, WithHeadings, WithMapping
{
    /**
     * Excel refuses a cell longer than 32767 characters.
     */
    private const CELL_LIMIT = 32000;

    /**
     * @param  Builder<ActivityLog>  $query  Already filtered, branch-scoped and ordered.
     */
    public function __construct(private readonly Builder $query) {}

    /**
     * @return Builder<ActivityLog>
     */
    public function query(): Builder
    {
        return $this->query->with('user:id,name');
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
        return self::columnHeadings();
    }

    /**
     * @return array<int, string>
     */
    public static function columnHeadings(): array
    {
        return ['When', 'Actor', 'Action', 'Subject', 'Description', 'IP address', 'Source', 'Old values', 'New values'];
    }

    /**
     * @param  ActivityLog  $row
     * @return array<int, string>
     */
    public function map($row): array
    {
        return array_map(self::cellSafe(...), self::columnValues($row));
    }

    /**
     * One row's nine display strings, in headings() order.
     *
     * @return array<int, string>
     */
    public static function columnValues(ActivityLog $log): array
    {
        $subject = $log->subject_type === null
            ? ''
            : class_basename($log->subject_type).' #'.$log->subject_id;

        return [
            $log->created_at?->format('Y-m-d H:i:s') ?? '',
            (string) ($log->user_name ?? $log->user?->name ?? 'System'),
            (string) $log->action,
            $subject,
            (string) ($log->description ?? ''),
            (string) ($log->ip_address ?? ''),
            (string) ($log->source ?? ''),
            self::formatValues($log->old_values),
            self::formatValues($log->changes),
        ];
    }

    /**
     * 'field: value; field: value' for a flat object, compact JSON for
     * anything nested or list-shaped, empty for null/empty. Values are only
     * ever rendered, never parsed or computed on, so decimal strings stay
     * exactly as they were stored.
     */
    public static function formatValues(mixed $values): string
    {
        if (! is_array($values) || $values === []) {
            return '';
        }

        $isFlat = ! array_is_list($values)
            && collect($values)->every(fn (mixed $value): bool => $value === null || is_scalar($value));

        if ($isFlat) {
            return collect($values)
                ->map(fn (mixed $value, string|int $field): string => $field.': '.self::scalarText($value))
                ->implode('; ');
        }

        return (string) json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    private static function scalarText(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };
    }

    /**
     * A user-typed description starting with '=' would be written as a
     * formula by the default value binder; a leading space keeps it text.
     */
    private static function cellSafe(string $value): string
    {
        if (str_starts_with($value, '=')) {
            $value = ' '.$value;
        }

        return mb_strlen($value) > self::CELL_LIMIT ? mb_substr($value, 0, self::CELL_LIMIT).'…' : $value;
    }
}
