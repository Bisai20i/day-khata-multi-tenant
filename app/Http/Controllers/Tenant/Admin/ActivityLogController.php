<?php

namespace App\Http\Controllers\Tenant\Admin;

use App\Exports\ActivityLogExport;
use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Agent;
use App\Models\Area;
use App\Models\Backup;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\CapitalPurchase;
use App\Models\CapitalPurchaseSettlement;
use App\Models\CapitalSale;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemSubcategory;
use App\Models\ItemUnit;
use App\Models\JournalVoucher;
use App\Models\MaterialIssueNote;
use App\Models\Notice;
use App\Models\PayComponent;
use App\Models\Payment;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\ProductionCompletion;
use App\Models\ProductionDirectCost;
use App\Models\ProductionEntry;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Quotation;
use App\Models\Receipt;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\StaffAdvance;
use App\Models\StaffMember;
use App\Models\StaffPayItem;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Branches\BranchMorphVisibility;
use App\Support\NepaliCalendar;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Read-only view over ActivityLog rows written by ActivityLogObserver (see
 * AppServiceProvider::boot()). Admin-only, per routes/tenant-activity-log.php.
 */
class ActivityLogController extends Controller
{
    /**
     * The PDF prints at most this many of the newest matching rows; the Excel
     * export is the unbounded one.
     */
    private const PDF_ROW_CAP = 1000;

    /**
     * The fixed list of models ActivityLogObserver is attached to, mirrored
     * here purely to populate the subject_type filter dropdown - kept in
     * sync with AppServiceProvider::boot()'s list by hand, same as every
     * other small duplicated list in this app (e.g.
     * StockMovementRegisterController's own movement-type label map).
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function subjectTypeOptions(): array
    {
        $models = [
            Sale::class,
            Purchase::class,
            SalesReturn::class,
            PurchaseReturn::class,
            StockAdjustment::class,
            StockTransfer::class,
            Receipt::class,
            Payment::class,
            JournalVoucher::class,
            FixedAsset::class,
            Quotation::class,
            CapitalSale::class,
            CapitalPurchase::class,
            CapitalPurchaseSettlement::class,
            MaterialIssueNote::class,
            ProductionEntry::class,
            ProductionDirectCost::class,
            ProductionCompletion::class,
            StaffMember::class,
            PayrollRun::class,
            PayrollPayment::class,
            StaffAdvance::class,
            PayComponent::class,
            StaffPayItem::class,
            // Also the subject of sign-in audit rows (actions login, logout,
            // login_failed) written by App\Listeners\LogAuthActivity, so
            // filtering by User shows them alongside user-account changes.
            User::class,
            FiscalYear::class,
            Role::class,
            Area::class,
            // Bulk area assignments (HandlesPartyAreas) - logged by hand, not by the observer.
            Customer::class,
            Supplier::class,
            // Saved purchase price changes made from a purchase bill
            // (ItemPurchasePriceUpdater) - logged by hand, not by the observer.
            Item::class,
            ItemUnit::class,
            ItemCategory::class,
            ItemSubcategory::class,
            Brand::class,
            Store::class,
            Branch::class,
            Agent::class,
            Project::class,
            Notice::class,
            CompanySetting::class,
            Backup::class,
        ];

        return collect($models)
            ->map(fn (string $class) => ['value' => $class, 'label' => class_basename($class)])
            ->values()
            ->all();
    }

    /**
     * The filtered, branch-scoped, newest-first log query shared by the page,
     * the PDF and the Excel export.
     *
     * @return Builder<ActivityLog>
     */
    private function filteredQuery(Request $request): Builder
    {
        $subjectType = $request->string('subject_type')->toString() ?: null;
        $from = $request->string('from')->toString() ?: null;
        $to = $request->string('to')->toString() ?: null;

        $query = ActivityLog::query();

        // activity_logs has no branch column, and a row's `changes` JSON
        // carries the document's own fields, so a branch-restricted user
        // must not see rows about another branch's documents. A no-op for
        // the owner and all-branch users (plan 12, section 5.7).
        BranchMorphVisibility::apply($query, 'subject_type', 'subject_id');

        return $query
            ->when($subjectType, fn ($query) => $query->where('subject_type', $subjectType))
            ->when($from, fn ($query) => $query->whereDate('created_at', '>=', $from))
            ->when($to, fn ($query) => $query->whereDate('created_at', '<=', $to))
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function pdf(Request $request)
    {
        $query = $this->filteredQuery($request);

        $total = (clone $query)->reorder()->count();
        $rows = $query->with('user:id,name')->limit(self::PDF_ROW_CAP)->get();

        $today = now()->toDateString();

        $pdf = Pdf::loadView('pdf.activity-log', [
            'company' => CompanySetting::current(),
            'documentNumber' => 'Activity Log',
            'documentDate' => $today,
            'dateAd' => $today,
            'dateBs' => NepaliCalendar::formatBs($today),
            'subjectType' => $request->string('subject_type')->toString() ?: null,
            'from' => $request->string('from')->toString() ?: null,
            'to' => $request->string('to')->toString() ?: null,
            'rows' => $rows,
            'total' => $total,
        ]);

        return $pdf->stream('activity-log.pdf');
    }

    public function export(Request $request)
    {
        return Excel::download(new ActivityLogExport($this->filteredQuery($request)), 'activity-log.xlsx');
    }

    public function index(Request $request): Response
    {
        $subjectType = $request->string('subject_type')->toString() ?: null;
        $from = $request->string('from')->toString() ?: null;
        $to = $request->string('to')->toString() ?: null;

        $logs = $this->filteredQuery($request)
            ->with('user:id,name')
            ->paginate(50)
            ->withQueryString();

        return Inertia::render('Tenant/Admin/ActivityLog/Index', [
            'logs' => $logs,
            'subjectTypes' => $this->subjectTypeOptions(),
            'filters' => [
                'subject_type' => $subjectType,
                'from' => $from,
                'to' => $to,
            ],
        ]);
    }
}
