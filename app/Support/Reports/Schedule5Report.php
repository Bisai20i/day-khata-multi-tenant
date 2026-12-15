<?php

namespace App\Support\Reports;

use App\Enums\FiscalYearStatus;
use App\Models\FiscalYear;
use App\Models\MasterBill;
use App\Support\Money\Money;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The IRD Schedule 5 "master bill" listing (rule 6(ङ), ird.md T-F1/T-N2/T-N3),
 * read from the stored `master_bills` table that MasterBillSync keeps current.
 *
 * One builder for every consumer - the Inertia page, the Excel, PDF and XML
 * exports - so a download can never disagree with the screen.
 *
 * Three rules the IRD imposes, all enforced here:
 *
 * 1. **Inactive rows stay listed** (rule 6(ज)). A cancelled, credit-noted or
 *    replaced bill is a row with `is_bill_active = false`; it is never
 *    filtered out unless the user explicitly asks for `status = active`.
 * 2. **Totals count active rows only.** A cancelled bill's amount is not
 *    revenue; it is shown (and counted in `inactive_count`) but not summed.
 *    Invoices and credit notes are totalled separately - netting them is the
 *    VAT books' job, not Schedule 5's.
 * 3. **Chronological order**: bill_date, then id (issue order within a day).
 *
 * Branch scoping comes from MasterBill's BelongsToBranch access scope, which
 * this class never bypasses: a branch-restricted user sees, exports and
 * totals only their own branches' rows.
 *
 * Money never passes through a float: row amounts are the Decimal-cast
 * strings as stored, totals are Money sums of exactly those strings.
 *
 * @phpstan-type Schedule5Filters array{from: string, to: string, fiscal_year_id: int|null, document_type: string|null, status: string|null, sync: string|null, search: string}
 * @phpstan-type Schedule5Totals array{count: int, amount: string, discount: string, taxable_amount: string, non_taxable_amount: string, export_amount: string, tax_amount: string, total_amount: string, vat_refund_amount: string}
 */
final class Schedule5Report
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const SYNC_SYNCED = 'synced';

    public const SYNC_UNSYNCED = 'unsynced';

    /** @var list<string> */
    public const DOCUMENT_TYPES = [MasterBill::DOCUMENT_INVOICE, MasterBill::DOCUMENT_CREDIT_NOTE];

    /** @var list<string> */
    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_INACTIVE];

    /** @var list<string> */
    public const SYNC_STATES = [self::SYNC_SYNCED, self::SYNC_UNSYNCED];

    /**
     * Money columns, in IRD column order. Each is listed per row and summed
     * per document type.
     *
     * @var list<string>
     */
    public const AMOUNT_KEYS = [
        'amount', 'discount', 'taxable_amount', 'non_taxable_amount', 'export_amount',
        'tax_amount', 'total_amount', 'vat_refund_amount',
    ];

    /**
     * @param  array{from?: string|null, to?: string|null, fiscal_year_id?: int|string|null, document_type?: string|null, status?: string|null, sync?: string|null, search?: string|null}  $filters
     * @return array{rows: list<array<string, mixed>>, totals: array{invoices: Schedule5Totals, credit_notes: Schedule5Totals, inactive_count: int}, filters: Schedule5Filters}
     *
     * @throws InvalidArgumentException On a malformed or half-supplied date range, an unknown fiscal year or an unknown enum value. Callers validate input first; this is the backstop for direct callers.
     */
    public function build(array $filters): array
    {
        $applied = $this->normalizeFilters($filters);

        $rows = [];
        $sums = [
            MasterBill::DOCUMENT_INVOICE => $this->emptySums(),
            MasterBill::DOCUMENT_CREDIT_NOTE => $this->emptySums(),
        ];
        $counts = [MasterBill::DOCUMENT_INVOICE => 0, MasterBill::DOCUMENT_CREDIT_NOTE => 0];
        $inactiveCount = 0;

        // One statement, hydrated one model at a time: a single consistent
        // read (no page can shift under a concurrent sync), and only the
        // plain row arrays - not every Eloquent model - are held in memory.
        foreach ($this->query($applied)->cursor() as $bill) {
            $row = $this->row($bill);
            $rows[] = $row;

            if (! $row['is_bill_active']) {
                $inactiveCount++;

                continue;
            }

            $type = $row['document_type'];

            if (! isset($sums[$type])) {
                continue;
            }

            $counts[$type]++;

            foreach (self::AMOUNT_KEYS as $key) {
                $sums[$type][$key] = $sums[$type][$key]->plus($row[$key]);
            }
        }

        return [
            'rows' => $rows,
            'totals' => [
                'invoices' => $this->totals($counts[MasterBill::DOCUMENT_INVOICE], $sums[MasterBill::DOCUMENT_INVOICE]),
                'credit_notes' => $this->totals($counts[MasterBill::DOCUMENT_CREDIT_NOTE], $sums[MasterBill::DOCUMENT_CREDIT_NOTE]),
                'inactive_count' => $inactiveCount,
            ],
            'filters' => $applied,
        ];
    }

    /**
     * The filtered, ordered query. The branch access scope stays on.
     *
     * The date bounds compare the raw column against `from` and the day
     * after `to` (exclusive), which is index-friendly on MySQL and correct
     * on SQLite whether the date was stored as `Y-m-d` or `Y-m-d H:i:s`.
     *
     * @param  Schedule5Filters  $filters
     * @return Builder<MasterBill>
     */
    private function query(array $filters): Builder
    {
        $search = $filters['search'];
        $dayAfterTo = Carbon::createFromFormat('!Y-m-d', $filters['to'])->addDay()->toDateString();

        return MasterBill::query()
            ->where('bill_date', '>=', $filters['from'])
            ->where('bill_date', '<', $dayAfterTo)
            ->when($filters['fiscal_year_id'] !== null, fn (Builder $query) => $query->where('fiscal_year_id', $filters['fiscal_year_id']))
            ->when($filters['document_type'] !== null, fn (Builder $query) => $query->where('document_type', $filters['document_type']))
            ->when($filters['status'] !== null, fn (Builder $query) => $query->where('is_bill_active', $filters['status'] === self::STATUS_ACTIVE))
            ->when($filters['sync'] !== null, fn (Builder $query) => $query->where('sync_with_ird', $filters['sync'] === self::SYNC_SYNCED))
            ->when($search !== '', function (Builder $query) use ($search): void {
                // '!' as the LIKE escape character with an explicit ESCAPE
                // clause: SQLite has no default escape and MySQL's '\' needs
                // different literal quoting, so '!' is portable (same as
                // ItemController::index and CbmsLogController).
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';

                $query->where(function (Builder $q) use ($like): void {
                    $q->whereRaw("bill_no LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("customer_name LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("customer_pan LIKE ? ESCAPE '!'", [$like]);
                });
            })
            ->orderBy('bill_date')
            ->orderBy('id');
    }

    /**
     * One listed row: scalars only, money as the stored decimal strings.
     *
     * @return array<string, mixed>
     */
    private function row(MasterBill $bill): array
    {
        return [
            'id' => (int) $bill->getKey(),
            'document_type' => $bill->document_type,
            'fiscal_year_bs' => $bill->fiscal_year_bs,
            'bill_no' => $bill->bill_no,
            'ref_bill_no' => $bill->ref_bill_no,
            'customer_name' => $bill->customer_name,
            'customer_pan' => $bill->customer_pan,
            'bill_date' => $bill->bill_date?->toDateString(),
            'bill_date_bs' => $bill->bill_date_bs,
            'amount' => $this->money($bill->amount),
            'discount' => $this->money($bill->discount),
            'taxable_amount' => $this->money($bill->taxable_amount),
            'non_taxable_amount' => $this->money($bill->non_taxable_amount),
            'export_amount' => $this->money($bill->export_amount),
            'tax_amount' => $this->money($bill->tax_amount),
            'total_amount' => $this->money($bill->total_amount),
            'vat_refund_amount' => $this->money($bill->vat_refund_amount),
            'sync_with_ird' => (bool) $bill->sync_with_ird,
            'synced_at' => $this->dateTime($bill->synced_at),
            'is_realtime' => (bool) $bill->is_realtime,
            'is_bill_printed' => (bool) $bill->is_bill_printed,
            'print_count' => (int) $bill->print_count,
            'printed_time' => $this->dateTime($bill->printed_time),
            'printed_by_name' => $bill->printed_by_name,
            'entered_by_name' => $bill->entered_by_name,
            'entered_at' => $this->dateTime($bill->entered_at),
            'payment_method' => $bill->payment_method,
            'transaction_id' => $bill->transaction_id,
            'is_bill_active' => (bool) $bill->is_bill_active,
            'inactive_reason' => $bill->inactive_reason,
            'cancel_reason' => $bill->cancel_reason,
        ];
    }

    /**
     * Validates and completes the filters: every key present, enums known,
     * and a concrete from/to range.
     *
     * Range precedence: an explicit from/to pair; else the chosen fiscal
     * year's own dates (so picking a past year does not intersect it with
     * the current year's default range and come back empty); else the open
     * fiscal year, falling back to month-to-date when none exists - the same
     * default SalesPurchaseReportController::resolveDateRange() uses.
     *
     * @param  array<string, mixed>  $filters
     * @return Schedule5Filters
     */
    private function normalizeFilters(array $filters): array
    {
        $from = $this->nullableString($filters['from'] ?? null);
        $to = $this->nullableString($filters['to'] ?? null);
        $rawFiscalYearId = $this->nullableString($filters['fiscal_year_id'] ?? null);

        if ($rawFiscalYearId !== null && ! ctype_digit($rawFiscalYearId)) {
            throw new InvalidArgumentException("Schedule 5 fiscal_year_id must be an integer, got \"{$rawFiscalYearId}\".");
        }

        $fiscalYearId = $rawFiscalYearId === null ? null : (int) $rawFiscalYearId;

        if (($from === null) !== ($to === null)) {
            throw new InvalidArgumentException('Schedule 5 needs both "from" and "to", or neither.');
        }

        if ($from !== null && $to !== null) {
            $this->assertDate($from, 'from');
            $this->assertDate($to, 'to');

            if ($from > $to) {
                throw new InvalidArgumentException('Schedule 5 "from" must not be after "to".');
            }
        } elseif ($fiscalYearId !== null) {
            $fiscalYear = FiscalYear::query()->find($fiscalYearId);

            if ($fiscalYear === null) {
                throw new InvalidArgumentException("Unknown fiscal year {$fiscalYearId}.");
            }

            [$from, $to] = [$fiscalYear->start_date->toDateString(), $fiscalYear->end_date->toDateString()];
        } else {
            [$from, $to] = $this->defaultRange();
        }

        return [
            'from' => $from,
            'to' => $to,
            'fiscal_year_id' => $fiscalYearId,
            'document_type' => $this->enum($filters['document_type'] ?? null, self::DOCUMENT_TYPES, 'document_type'),
            'status' => $this->enum($filters['status'] ?? null, self::STATUSES, 'status'),
            'sync' => $this->enum($filters['sync'] ?? null, self::SYNC_STATES, 'sync'),
            'search' => trim((string) ($filters['search'] ?? '')),
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function defaultRange(): array
    {
        $fiscalYear = FiscalYear::query()->where('status', FiscalYearStatus::Open)->first();

        if ($fiscalYear !== null) {
            return [$fiscalYear->start_date->toDateString(), $fiscalYear->end_date->toDateString()];
        }

        return [now()->startOfMonth()->toDateString(), now()->toDateString()];
    }

    private function assertDate(string $value, string $key): void
    {
        $parts = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) === 1
            ? [(int) $matches[2], (int) $matches[3], (int) $matches[1]]
            : null;

        if ($parts === null || ! checkdate(...$parts)) {
            throw new InvalidArgumentException("Schedule 5 \"{$key}\" must be a Y-m-d date, got \"{$value}\".");
        }
    }

    /**
     * @param  list<string>  $allowed
     */
    private function enum(mixed $value, array $allowed, string $key): ?string
    {
        $value = $this->nullableString($value);

        if ($value === null) {
            return null;
        }

        if (! in_array($value, $allowed, true)) {
            throw new InvalidArgumentException("Unknown Schedule 5 {$key} \"{$value}\".");
        }

        return $value;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * The Decimal cast already returns a 2-dp string; the columns are NOT
     * NULL with a 0 default, but a null is normalised to "0.00" rather than
     * leaking into a sum or an export cell.
     */
    private function money(?string $value): string
    {
        return $value ?? Money::zero()->toString();
    }

    private function dateTime(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : null;
    }

    /**
     * @return array<string, Money>
     */
    private function emptySums(): array
    {
        return array_fill_keys(self::AMOUNT_KEYS, Money::zero());
    }

    /**
     * @param  array<string, Money>  $sums
     * @return Schedule5Totals
     */
    private function totals(int $count, array $sums): array
    {
        $totals = ['count' => $count];

        foreach (self::AMOUNT_KEYS as $key) {
            $totals[$key] = $sums[$key]->toString();
        }

        return $totals;
    }
}
