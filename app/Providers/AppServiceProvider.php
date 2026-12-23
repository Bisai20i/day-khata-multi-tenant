<?php

namespace App\Providers;

use App\Listeners\RecordProvisioningFailure;
use App\Models\Agent;
use App\Models\Area;
use App\Models\Backup;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\CapitalPurchase;
use App\Models\CapitalPurchaseSettlement;
use App\Models\CapitalSale;
use App\Models\CbmsInvoiceLog;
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
use App\Models\PlatformAdmin;
use App\Models\PrintLog;
use App\Models\ProductionCompletion;
use App\Models\ProductionDirectCost;
use App\Models\ProductionEntry;
use App\Models\Project;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Quotation;
use App\Models\Receipt;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\StaffAdvance;
use App\Models\StaffMember;
use App\Models\StaffPayItem;
use App\Models\StockAdjustment;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Observers\ActivityLogObserver;
use App\Observers\MasterBillObserver;
use App\Support\Branches\BranchContext;
use App\Support\Branches\BranchPrintDetails;
use App\Support\Cbms\CbmsClientContract;
use App\Support\Cbms\LiveHttpCbmsClient;
use App\Support\Cbms\SimulationCbmsClient;
use App\Support\Printing\PrintablePdf;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Every Pdf::...->stream() sends Nepali documents to the browser to print.
        $this->app->bind('dompdf.wrapper', fn ($app) => new PrintablePdf($app['dompdf'], $app['config'], $app['files'], $app['view']));

        // IRD CBMS client. Singleton so SimulationCbmsClient keeps its
        // in-memory state within a process. Only an explicit `simulation`
        // or `live` mode is accepted: any other value (a typo, an empty
        // string) fails loudly instead of silently simulating and marking
        // invoices as sent when nothing reached IRD.
        $this->app->singleton(CbmsClientContract::class, function (): CbmsClientContract {
            $mode = config('services.cbms.mode');

            return match ($mode) {
                'simulation' => new SimulationCbmsClient,
                'live' => new LiveHttpCbmsClient,
                default => throw new \RuntimeException('CBMS mode "'.(is_scalar($mode) ? $mode : gettype($mode)).'" is not supported: use "simulation" or "live".'),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $trustedProxies = config('app.trusted_proxies');
        if (is_string($trustedProxies) && trim($trustedProxies) !== '') {
            TrustProxies::at(
                trim($trustedProxies) === '*' ? '*' : array_map('trim', explode(',', $trustedProxies)),
            );
        }

        if (config('app.force_https')) {
            URL::forceScheme('https');
        }

        // Tenant-scoped audit trail: attach ActivityLogObserver to every
        // financial model via Eloquent's global observer registration
        // instead of editing each model's own file - keeps this the only
        // place that knows about the activity-log feature, so it never
        // collides with other passes that own these models' files.
        // Schedule 5 (IRD 6(ङ)) stored master bills, kept current as invoices,
        // credit notes, prints and CBMS sends change.
        Sale::observe(MasterBillObserver::class);
        SalesReturn::observe(MasterBillObserver::class);
        PrintLog::observe(MasterBillObserver::class);
        CbmsInvoiceLog::observe(MasterBillObserver::class);

        Sale::observe(ActivityLogObserver::class);
        Purchase::observe(ActivityLogObserver::class);
        SalesReturn::observe(ActivityLogObserver::class);
        PurchaseReturn::observe(ActivityLogObserver::class);
        StockAdjustment::observe(ActivityLogObserver::class);
        Receipt::observe(ActivityLogObserver::class);
        Payment::observe(ActivityLogObserver::class);
        JournalVoucher::observe(ActivityLogObserver::class);
        FixedAsset::observe(ActivityLogObserver::class);
        Quotation::observe(ActivityLogObserver::class);
        CapitalSale::observe(ActivityLogObserver::class);
        CapitalPurchase::observe(ActivityLogObserver::class);
        CapitalPurchaseSettlement::observe(ActivityLogObserver::class);
        MaterialIssueNote::observe(ActivityLogObserver::class);
        ProductionEntry::observe(ActivityLogObserver::class);
        ProductionDirectCost::observe(ActivityLogObserver::class);
        ProductionCompletion::observe(ActivityLogObserver::class);
        StaffMember::observe(ActivityLogObserver::class);
        PayrollRun::observe(ActivityLogObserver::class);
        PayrollPayment::observe(ActivityLogObserver::class);
        StaffAdvance::observe(ActivityLogObserver::class);
        PayComponent::observe(ActivityLogObserver::class);
        StaffPayItem::observe(ActivityLogObserver::class);
        User::observe(ActivityLogObserver::class);
        Area::observe(ActivityLogObserver::class);
        // Covers close()/reopen()/relock() - each is a plain field-setting
        // update() under the hood, so the generic observer's 'updated'
        // write already logs them without any bespoke logging call.
        FiscalYear::observe(ActivityLogObserver::class);
        // Master data and settings (IRD 6(ञ) audit trail). Item is observed in
        // full now: the observer redacts purchase_rate (and ItemUnit's), so an
        // 'updated' row can no longer leak another branch's purchase rate
        // (plan 12, invariant I6) to a branch-restricted viewer.
        Item::observe(ActivityLogObserver::class);
        Customer::observe(ActivityLogObserver::class);
        Supplier::observe(ActivityLogObserver::class);
        ItemUnit::observe(ActivityLogObserver::class);
        ItemCategory::observe(ActivityLogObserver::class);
        ItemSubcategory::observe(ActivityLogObserver::class);
        Brand::observe(ActivityLogObserver::class);
        Store::observe(ActivityLogObserver::class);
        Branch::observe(ActivityLogObserver::class);
        Agent::observe(ActivityLogObserver::class);
        Project::observe(ActivityLogObserver::class);
        Notice::observe(ActivityLogObserver::class);
        CompanySetting::observe(ActivityLogObserver::class);
        // Not VoucherSequence (its counter moves on every bill; the bills
        // themselves are logged) and not PrintLog (already append-only).
        // Backup rows change status as a job runs, so creation only.
        Backup::created(fn (Backup $backup) => app(ActivityLogObserver::class)->created($backup));

        // BranchContext caches the Main id, the allowed-branch sets and the
        // active flags for the lifetime of a request. Drop that cache when a
        // branch is created or (de)activated, or when a user's branch access
        // changes; other user saves (remember token, profile) must not clear
        // the UI's branch selection that flush() also resets.
        Branch::saved(fn () => BranchContext::flush());
        Branch::deleted(fn () => BranchContext::flush());
        User::saved(function (User $user): void {
            if ($user->wasChanged(['all_branches', 'default_branch_id', 'is_active'])) {
                BranchContext::flush();
            }
        });

        // The one place a printed document's header learns its branch's
        // address, phone, email and PAN (plan 12, BR21). The shared layout
        // (every A4/A5 document), the IRD invoice view (its included parts
        // inherit the data) and the thermal receipt read $branchPrintDetails;
        // for anything but a multi-branch company it is the company's own
        // details, so single-branch prints are unchanged.
        View::composer(
            ['pdf.layout', 'pdf.sale', 'pdf.sale-receipt'],
            fn (ViewContract $view) => $view->with('branchPrintDetails', BranchPrintDetails::forView($view->getData())),
        );

        // Owner-only central actions: platform settings changes, tenant
        // delete, platform-admin management. 'support' admins can do
        // everything else (view, impersonate, suspend/resume, view users/
        // audit log).
        Gate::define('platform-owner', fn (PlatformAdmin $admin): bool => $admin->isOwner());

        // See App\Listeners\RecordProvisioningFailure's own docblock for why
        // this hooks the framework's JobFailed event rather than the
        // TenancyServiceProvider pipeline directly.
        Event::listen(JobFailed::class, RecordProvisioningFailure::class);
    }
}
