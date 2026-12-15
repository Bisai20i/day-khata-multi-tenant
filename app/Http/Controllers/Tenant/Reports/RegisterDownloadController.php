<?php

namespace App\Http\Controllers\Tenant\Reports;

use App\Enums\FiscalYearStatus;
use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\FiscalYear;
use App\Support\Branches\BranchFilter;
use App\Support\NepaliCalendar;
use App\Support\Reports\RegisterFormat;
use App\Support\Reports\RegisterXml;
use App\Support\Reports\UnifiedVatRegister;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * PDF and XML downloads of the Sales Register, Purchase Register and Unified
 * VAT Register (ird.md #10).
 *
 * Rows and totals come from the very builders behind the screens and Excel
 * exports (SalesPurchaseReportController::salesRegisterPayload() and
 * purchaseRegisterPayload(), and the four VAT book payloads through
 * UnifiedVatRegister::build()), so every format shows identical figures for
 * the same filters. Authorisation is route middleware, matching each
 * register's existing export route.
 *
 * The PDF lists at most PDF_ROW_CAP rows (Dompdf's memory and time grow with
 * every table row, and a busy year's register runs to tens of thousands);
 * its totals are still those of the full filtered set, and the sheet says so
 * and points at the XML and Excel downloads, which are never capped.
 */
class RegisterDownloadController extends Controller
{
    /**
     * Same cap as the Print Log, Activity Log and Cancelled Documents PDFs.
     * Read through `static::` so a test can bind a subclass with a smaller cap.
     */
    public const PDF_ROW_CAP = 1000;

    public function __construct(private readonly SalesPurchaseReportController $reports) {}

    public function pdf(Request $request, string $register)
    {
        $data = $this->payload($request, $register);
        $today = Carbon::today()->toDateString();
        $format = RegisterFormat::for($register);

        $pdf = Pdf::loadView('pdf.register', [
            'company' => CompanySetting::current(),
            'format' => $format,
            'documentNumber' => "{$format['title']} {$data['from']} to {$data['to']}",
            'documentDate' => $today,
            'dateAd' => $today,
            'dateBs' => NepaliCalendar::formatBs($today),
            'branchFilterLabel' => $data['branchLabel'],
            'withBranch' => $data['branchLabel'] !== null,
            'from' => $data['from'],
            'to' => $data['to'],
            'rows' => $data['rows']->take(static::PDF_ROW_CAP)->all(),
            'summary' => $data['summary'],
            'count' => $data['rows']->count(),
            'postedCount' => $data['postedCount'],
        ]);

        return $pdf->stream("{$register}-{$data['from']}-to-{$data['to']}.pdf");
    }

    public function xml(Request $request, string $register)
    {
        $data = $this->payload($request, $register);

        $xml = RegisterXml::render(
            $register,
            $data['rows'],
            $data['summary'],
            CompanySetting::current(),
            $data['from'],
            $data['to'],
            $data['branchLabel'],
            $data['postedCount'],
        );

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'."{$register}-{$data['from']}-to-{$data['to']}.xml".'"',
        ]);
    }

    /**
     * `postedCount` is the number of rows the Sales / Purchase Register
     * totals are summed over (posted documents only, the same `status ===
     * 'posted'` filter as the payload builders), so the downloads can say
     * "N posted of M listed" instead of passing the listed count off as the
     * count behind the totals. Null for the Unified VAT Register, whose
     * totals cover every listed line (cancellations as negative lines).
     *
     * @return array{rows: Collection<int, array<string, mixed>>, summary: list<array{node: string, label: string, values: array<string, string|int>}>, from: string, to: string, branchLabel: ?string, postedCount: ?int}
     */
    private function payload(Request $request, string $register): array
    {
        abort_unless(in_array($register, RegisterFormat::slugs(), true), 404);

        [$from, $to] = $this->resolveDateRange($request);
        $storeId = $request->integer('store_id') ?: null;
        $branchFilter = BranchFilter::fromRequest($request);
        $branchLabel = $branchFilter->isActive() ? $branchFilter->label() : null;

        if ($register === RegisterFormat::VAT_REGISTER) {
            $built = UnifiedVatRegister::build(
                $this->reports->salesVatBookPayload($from, $to, $storeId, $branchFilter)['rows'],
                $this->reports->salesReturnRegisterPayload($from, $to, $storeId, $branchFilter)['rows'],
                $this->reports->purchaseVatBookPayload($from, $to, $storeId, $branchFilter)['rows'],
                $this->reports->purchaseReturnRegisterPayload($from, $to, $storeId, $branchFilter)['rows'],
            );

            $net = $built['totals']['netVatPayable'];

            return [
                'rows' => collect($built['rows']),
                'summary' => [
                    ['node' => 'OutputVat', 'label' => 'Output VAT (Sales side)', 'values' => $built['totals']['output']],
                    ['node' => 'InputVat', 'label' => 'Input VAT (Purchase side)', 'values' => $built['totals']['input']],
                    ['node' => 'NetVatPayable', 'label' => 'Net VAT Payable (Output - Input), negative is refundable', 'values' => ['vat_amount' => $net]],
                ],
                'from' => $from,
                'to' => $to,
                'branchLabel' => $branchLabel,
                'postedCount' => null,
            ];
        }

        $paymentMode = $request->string('payment_mode')->toString();
        $paymentMode = in_array($paymentMode, ['cash', 'bank', 'partial', 'credit'], true) ? $paymentMode : null;
        $search = $request->string('search')->trim()->toString();

        $data = $register === RegisterFormat::SALES_REGISTER
            ? $this->reports->salesRegisterPayload($from, $to, $request->integer('customer_id') ?: null, $storeId, $paymentMode, $search, $branchFilter)
            : $this->reports->purchaseRegisterPayload($from, $to, $request->integer('supplier_id') ?: null, $storeId, $paymentMode, $search, $branchFilter);

        return [
            'rows' => $data['rows']->values()->map(fn (array $row, int $index): array => ['sn' => $index + 1, ...$row]),
            'summary' => [['node' => 'Totals', 'label' => 'Total', 'values' => $data['totals']]],
            'from' => $from,
            'to' => $to,
            'branchLabel' => $branchLabel,
            'postedCount' => $data['rows']->filter(fn (array $row): bool => $row['status'] === 'posted')->count(),
        ];
    }

    /**
     * Strict, as the on-screen registers: a malformed or half-supplied range,
     * or an unknown store / customer / supplier, is a 422. With no range, the
     * open fiscal year (else the current month).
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
