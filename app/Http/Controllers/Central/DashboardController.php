<?php

namespace App\Http\Controllers\Central;

use App\Enums\TenantStatus;
use App\Http\Controllers\Controller;
use App\Models\PlatformAdminActivityLog;
use App\Models\Tenant;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Replaces the inline closure that used to live in routes/central-auth.php.
 * Read-only aggregate view over Tenant/PlatformAdminActivityLog - no writes,
 * no new schema.
 */
class DashboardController extends Controller
{
    public function index(): Response
    {
        // toBase() skips Eloquent hydration/casting: without it, ->status
        // would come back as a TenantStatus enum instance rather than a
        // plain string, and pluck('count', 'status') would key the
        // resulting collection by that enum object instead of its value.
        $statusCounts = Tenant::query()->toBase()
            ->selectRaw('status, count(*) as count')
            ->groupBy('status')
            ->pluck('count', 'status');

        $tenantsInGrace = Tenant::query()->inGrace()->orderBy('grace_ends_on')->get();

        // Most recently expired first.
        $tenantsExpired = Tenant::query()->expired()->orderByDesc('grace_ends_on')->get();

        // Trials and licenses alike. The prop keeps its trial-only name.
        $trialsExpiringSoon = Tenant::query()
            ->whereBetween('access_ends_on', [now()->toDateString(), now()->addDays(7)->toDateString()])
            ->orderBy('access_ends_on')
            ->get();

        $recentActivity = PlatformAdminActivityLog::query()
            ->with(['platformAdmin:id,name', 'tenant:id,company_name'])
            ->latest('created_at')
            ->latest('id')
            ->limit(10)
            ->get();

        return Inertia::render('Central/Dashboard', [
            'stats' => [
                'total' => (int) $statusCounts->sum(),
                'active' => (int) $statusCounts->get(TenantStatus::Active->value, 0),
                'provisioning' => (int) $statusCounts->get(TenantStatus::Provisioning->value, 0),
                'suspended' => (int) $statusCounts->get(TenantStatus::Suspended->value, 0),
                'created_this_week' => Tenant::where('created_at', '>=', now()->startOfWeek())->count(),
                'created_this_month' => Tenant::where('created_at', '>=', now()->startOfMonth())->count(),
            ],
            'tenantsInGrace' => $tenantsInGrace->map(fn (Tenant $tenant): array => [
                'id' => $tenant->id,
                'company_name' => $tenant->company_name,
                'grace_ends_on' => $tenant->subscription()->graceEndsOn,
                'days_left' => $tenant->subscription()->daysLeft(),
            ])->values(),
            'tenantsExpired' => $tenantsExpired->map(fn (Tenant $tenant): array => [
                'id' => $tenant->id,
                'company_name' => $tenant->company_name,
                'grace_ends_on' => $tenant->subscription()->graceEndsOn,
            ])->values(),
            'trialsExpiringSoon' => $trialsExpiringSoon->map(fn (Tenant $tenant): array => [
                'id' => $tenant->id,
                'company_name' => $tenant->company_name,
                'ends_on' => $tenant->subscription()->accessEndsOn,
                'kind' => $tenant->subscription()->kind,
            ])->values(),
            'recentActivity' => $recentActivity->map(fn (PlatformAdminActivityLog $log): array => [
                'id' => $log->id,
                'action' => $log->action,
                'platform_admin' => $log->platformAdmin?->name,
                'tenant' => $log->tenant?->company_name,
                'created_at' => $log->created_at?->copy()->setTimezone('Asia/Kathmandu')->format('Y-m-d H:i:s'),
            ])->values(),
        ]);
    }
}
