<?php

namespace App\Http\Controllers\Tenant\Reports;

use App\Enums\FiscalYearStatus;
use App\Exports\PurchaseRegisterExport;
use App\Exports\SalesRegisterExport;
use App\Http\Controllers\Controller;
use App\Models\FiscalYear;
use App\Models\Purchase;
use App\Models\Sale;
use App\Support\Branches\BranchFilter;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Excel downloads for the Sales Register and the Purchase Register.
 *
 * The two screens are rendered by SalesPurchaseReportController::salesRegister()
 * and ::purchaseRegister(); these actions apply the very same filters (period,
 * customer/supplier, store, payment mode, search, branch) and the same row
 * shaping, so the sheet always matches the screen. Cancelled documents are
 * listed (audit trail) but excluded from the totals, as on screen (T15-13).
 * Trading purchases only, as the Purchase Register screen (audit T15-7).
 *
 * Money never passes through a float here: rows carry the stored DECIMAL
 * strings, totals are `Money::sum()` over the posted rows, and the export
 * classes convert to a number only at the Excel cell boundary.
 */
class SalesPurchaseRegisterExportController extends Controller
{
    private const TOTAL_KEYS = ['subtotal', 'nontaxable_amount', 'taxable_amount', 'vat_amount', 'round_off', 'total'];

    public function salesRegisterExport(Request $request)
    {
        [$from, $to] = $this->resolveDateRange($request);
        $customerId = $request->integer('customer_id') ?: null;
        $storeId = $request->integer('store_id') ?: null;
        $paymentMode = $this->resolvePaymentMode($request);
        $search = $request->string('search')->trim()->toString();
        $branchFilter = BranchFilter::fromRequest($request);

        $sales = Sale::query()
            ->with(['customer:id,name'])
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->tap(fn (Builder $query) => $branchFilter->applyToDocuments($query, 'sales.branch_id'))
            ->when($customerId, fn (Builder $query) => $query->where('customer_id', $customerId))
            ->when($storeId, fn (Builder $query) => $query->where('store_id', $storeId))
            ->when($paymentMode, fn (Builder $query) => $query->where('payment_mode', $paymentMode))
            ->when($search !== '', function (Builder $query) use ($search) {
                $query->where(function (Builder $q) use ($search) {
                    $q->where('invoice_number', 'like', "%{$search}%")
                        ->orWhere('buyer_name', 'like', "%{$search}%")
                        ->orWhere('chalani_number', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', "%{$search}%"));
                });
            })
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        $rows = $sales->map(function (Sale $sale) use ($branchFilter) {
            return [
                'date' => $sale->date->toDateString(),
                'invoice_number' => $sale->invoice_number,
                'invoice_type' => $sale->invoice_type,
                'chalani_number' => $sale->chalani_number,
                'customer' => $sale->buyer_name ?? $sale->customer?->name,
                'subtotal' => Money::of($sale->taxable_amount)->plus(Money::of($sale->nontaxable_amount))->toString(),
                'nontaxable_amount' => $sale->nontaxable_amount,
                'taxable_amount' => $sale->taxable_amount,
                'vat_amount' => $sale->vat_amount,
                'round_off' => $sale->round_off,
                'total' => $sale->total,
                'payment_mode' => $sale->payment_mode,
                'status' => $sale->status,
                ...$branchFilter->rowBranch($sale->branch_id),
            ];
        })->values();

        return Excel::download(
            new SalesRegisterExport(
                $this->numbered($rows),
                $this->postedTotals($rows),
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

        $purchases = Purchase::query()
            ->with(['supplier:id,name,tpin'])
            ->whereDate('date', '>=', $from)
            ->whereDate('date', '<=', $to)
            ->tap(fn (Builder $query) => $branchFilter->applyToDocuments($query, 'purchases.branch_id'))
            ->when($supplierId, fn (Builder $query) => $query->where('supplier_id', $supplierId))
            ->when($storeId, fn (Builder $query) => $query->where('store_id', $storeId))
            ->when($paymentMode, fn (Builder $query) => $query->where('payment_mode', $paymentMode))
            ->when($search !== '', function (Builder $query) use ($search) {
                $query->where(function (Builder $q) use ($search) {
                    $q->where('bill_number', 'like', "%{$search}%")
                        ->orWhereHas('supplier', fn ($sq) => $sq->where('name', 'like', "%{$search}%"));
                });
            })
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        $rows = $purchases->map(function (Purchase $purchase) use ($branchFilter) {
            return [
                'date' => $purchase->date->toDateString(),
                'bill_number' => $purchase->bill_number,
                'pan_number' => $purchase->pan_number ?: $purchase->supplier?->tpin,
                'supplier' => $purchase->supplier?->name,
                'subtotal' => Money::of($purchase->taxable_amount)->plus(Money::of($purchase->nontaxable_amount))->toString(),
                'nontaxable_amount' => $purchase->nontaxable_amount,
                'taxable_amount' => $purchase->taxable_amount,
                'vat_amount' => $purchase->vat_amount,
                'round_off' => $purchase->round_off,
                'total' => $purchase->total,
                'payment_mode' => $purchase->payment_mode,
                'status' => $purchase->status,
                ...$branchFilter->rowBranch($purchase->branch_id),
            ];
        })->values();

        return Excel::download(
            new PurchaseRegisterExport(
                $this->numbered($rows),
                $this->postedTotals($rows),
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
     * Totals over posted documents only: a cancelled one is listed but never counted.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, string>
     */
    private function postedTotals(Collection $rows): array
    {
        $posted = $rows->filter(fn (array $row) => $row['status'] === 'posted');
        $totals = [];

        foreach (self::TOTAL_KEYS as $key) {
            $totals[$key] = Money::sum($posted->map(fn (array $row) => Money::of($row[$key] ?? '0')))->toString();
        }

        return $totals;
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
