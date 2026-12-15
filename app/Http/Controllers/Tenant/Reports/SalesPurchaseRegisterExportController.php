<?php

namespace App\Http\Controllers\Tenant\Reports;

use App\Enums\FiscalYearStatus;
use App\Exports\PurchaseRegisterExport;
use App\Exports\SalesRegisterExport;
use App\Http\Controllers\Controller;
use App\Models\FiscalYear;
use App\Support\Branches\BranchFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Excel downloads for the Sales Register and the Purchase Register.
 *
 * Rows and totals come from SalesPurchaseReportController::salesRegisterPayload()
 * and ::purchaseRegisterPayload(), the very builders behind the two screens
 * and the PDF/XML downloads, so the sheet can never drift from the screen
 * (filters, search escaping, row shaping). Cancelled documents are listed
 * (audit trail) but excluded from the totals, as on screen (T15-13). Trading
 * purchases only, as the Purchase Register screen (audit T15-7).
 *
 * Money never passes through a float here: rows carry the stored DECIMAL
 * strings, totals are the builders' exact `Money::sum()` over posted rows,
 * and the export classes convert to a number only at the Excel cell boundary.
 */
class SalesPurchaseRegisterExportController extends Controller
{
    public function __construct(private readonly SalesPurchaseReportController $reports) {}

    public function salesRegisterExport(Request $request)
    {
        [$from, $to] = $this->resolveDateRange($request);
        $customerId = $request->integer('customer_id') ?: null;
        $storeId = $request->integer('store_id') ?: null;
        $paymentMode = $this->resolvePaymentMode($request);
        $search = $request->string('search')->trim()->toString();
        $branchFilter = BranchFilter::fromRequest($request);

        $data = $this->reports->salesRegisterPayload($from, $to, $customerId, $storeId, $paymentMode, $search, $branchFilter);

        return Excel::download(
            new SalesRegisterExport(
                $this->numbered($data['rows']),
                $data['totals'],
                $branchFilter->isActive(),
                $branchFilter->isActive() ? $branchFilter->label() : null,
                $from,
                $to,
            ),
            "sales-register-{$from}-to-{$to}.xlsx",
        );
    }

    public function purchaseRegisterExport(Request $request)
    {
        [$from, $to] = $this->resolveDateRange($request);
        $supplierId = $request->integer('supplier_id') ?: null;
        $storeId = $request->integer('store_id') ?: null;
        $paymentMode = $this->resolvePaymentMode($request);
        $search = $request->string('search')->trim()->toString();
        $branchFilter = BranchFilter::fromRequest($request);

        $data = $this->reports->purchaseRegisterPayload($from, $to, $supplierId, $storeId, $paymentMode, $search, $branchFilter);

        return Excel::download(
            new PurchaseRegisterExport(
                $this->numbered($data['rows']),
                $data['totals'],
                $branchFilter->isActive(),
                $branchFilter->isActive() ? $branchFilter->label() : null,
                $from,
                $to,
            ),
            "purchase-register-{$from}-to-{$to}.xlsx",
        );
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function numbered(Collection $rows): Collection
    {
        return $rows->values()->map(fn (array $row, int $index): array => ['sn' => $index + 1, ...$row]);
    }

    /**
     * @return 'cash'|'bank'|'partial'|'credit'|null
     */
    private function resolvePaymentMode(Request $request): ?string
    {
        $mode = $request->string('payment_mode')->toString();

        return in_array($mode, ['cash', 'bank', 'partial', 'credit'], true) ? $mode : null;
    }

    /**
     * Same strict rules as the register screens: a malformed or reversed
     * range, a lone `from` or `to`, or an unknown store / customer / supplier
     * is a 422, never a silent fallback. With no range, the open fiscal year,
     * else month-to-date.
     *
     * @return array{0: string, 1: string}
     */
    private function resolveDateRange(Request $request): array
    {
        $request->validate([
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'store_id' => ['nullable', 'integer', 'exists:stores,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
        ]);

        $from = $request->string('from')->toString();
        $to = $request->string('to')->toString();

        if ($from !== '' && $to !== '') {
            return [$from, $to];
        }

        $fiscalYear = FiscalYear::query()->where('status', FiscalYearStatus::Open)->first();

        if ($fiscalYear) {
            return [$fiscalYear->start_date->toDateString(), $fiscalYear->end_date->toDateString()];
        }

        return [now()->startOfMonth()->toDateString(), now()->toDateString()];
    }
}
