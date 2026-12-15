<?php

declare(strict_types=1);

namespace App\Http\Controllers\Central\Tenants;

use App\Http\Controllers\Controller;
use App\Models\CbmsInvoiceLog;
use App\Models\CompanySetting;
use App\Models\PlatformAdmin;
use App\Models\PlatformAdminActivityLog;
use App\Models\Tenant;
use App\Support\Cbms\CbmsLogResolution;
use App\Support\Cbms\CbmsSendService;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Platform-admin view of one tenant's CBMS (IRD e-billing) sync log, with the
 * two person-triggered resolutions for a stuck row: retry the send, or mark
 * it sent after checking the IRD portal. Protected by the "platform" guard,
 * see routes/central-cbms-logs.php.
 *
 * cbms_invoice_logs lives in each tenant's own database, so every read and
 * write runs inside Tenant::run() (same pattern as
 * TenantCompanySettingController). Route-model binding cannot reach a tenant
 * table from the central request, so {log} is a plain integer id loaded
 * inside run(). Every value returned from run() is a plain array: Inertia
 * serializes props after tenancy has ended, and a tenant-connection model
 * serialized then would reach for a purged connection. Tenant::run() restores
 * nothing when its callback throws, so runInTenant() ends tenancy by hand
 * before rethrowing (same as the cbms:* commands).
 */
class CbmsLogController extends Controller
{
    private const PER_PAGE = 25;

    /**
     * The statuses a person may retry or mark as sent. 'syncing' may be
     * mid-send, 'pending' has not been tried, 'sent'/'skipped' are final.
     */
    private const RESOLVABLE_STATUSES = [
        CbmsInvoiceLog::STATUS_FAILED,
        CbmsInvoiceLog::STATUS_NEEDS_REVIEW,
    ];

    private const STATUS_LABELS = [
        CbmsInvoiceLog::STATUS_PENDING => 'Pending',
        CbmsInvoiceLog::STATUS_SYNCING => 'Syncing',
        CbmsInvoiceLog::STATUS_SENT => 'Sent',
        CbmsInvoiceLog::STATUS_FAILED => 'Failed',
        CbmsInvoiceLog::STATUS_NEEDS_REVIEW => 'Needs review',
        CbmsInvoiceLog::STATUS_SKIPPED => 'Skipped',
    ];

    private const DOCUMENT_TYPE_LABELS = [
        CbmsInvoiceLog::DOCUMENT_BILL => 'Bill',
        CbmsInvoiceLog::DOCUMENT_BILL_RETURN => 'Credit note (bill return)',
    ];

    private const MAX_FLASH_DETAIL_LENGTH = 200;

    public function index(Request $request, Tenant $tenant): Response|RedirectResponse
    {
        if (! $tenant->databaseExists()) {
            return $this->missingDatabase($tenant);
        }

        // query() + is_string: an array value (?status[]=x) must not become a 500.
        $status = $request->query('status');
        $status = is_string($status) && array_key_exists($status, self::STATUS_LABELS) ? $status : null;

        $documentType = $request->query('document_type');
        $documentType = is_string($documentType) && array_key_exists($documentType, self::DOCUMENT_TYPE_LABELS) ? $documentType : null;

        $search = $request->query('search');
        $search = is_string($search) ? trim($search) : '';
        $search = $search === '' ? null : mb_substr($search, 0, 100);

        [$logs, $counts, $cbmsEnabled, $irdModeEnabled] = $this->runInTenant($tenant, function () use ($status, $documentType, $search): array {
            $logs = CbmsInvoiceLog::query()
                ->when($status, fn (Builder $query, string $value) => $query->where('status', $value))
                ->when($documentType, fn (Builder $query, string $value) => $query->where('document_type', $value))
                ->when($search !== null, fn (Builder $query) => $this->applySearch($query, (string) $search))
                ->orderByDesc('id')
                ->paginate(self::PER_PAGE)
                ->withQueryString()
                ->through(fn (CbmsInvoiceLog $log): array => $this->row($log))
                ->toArray();

            $counts = array_fill_keys(array_keys(self::STATUS_LABELS), 0);

            CbmsInvoiceLog::query()
                ->selectRaw('status, COUNT(*) as aggregate')
                ->groupBy('status')
                ->toBase()
                ->get()
                ->each(function (object $row) use (&$counts): void {
                    if (array_key_exists((string) $row->status, $counts)) {
                        $counts[(string) $row->status] = (int) $row->aggregate;
                    }
                });

            // first(), not current(): a read-only page must not create the
            // settings row as a side effect.
            $settings = CompanySetting::query()->first();

            return [
                $logs,
                $counts,
                (bool) $settings?->cbms_enabled,
                (bool) $settings?->ird_mode_enabled,
            ];
        });

        return Inertia::render('Central/Tenants/CbmsLogs/Index', [
            'tenant' => $this->tenantProps($tenant),
            'logs' => $logs,
            'filters' => [
                'status' => $status,
                'document_type' => $documentType,
                'search' => $search,
            ],
            'counts' => $counts,
            'cbmsEnabled' => $cbmsEnabled,
            'irdModeEnabled' => $irdModeEnabled,
            'statusOptions' => $this->options(self::STATUS_LABELS),
            'documentTypeOptions' => $this->options(self::DOCUMENT_TYPE_LABELS),
        ]);
    }

    public function show(Tenant $tenant, int $log): Response|RedirectResponse
    {
        if (! $tenant->databaseExists()) {
            return $this->missingDatabase($tenant);
        }

        $data = $this->runInTenant($tenant, function () use ($log): ?array {
            $row = CbmsInvoiceLog::query()->find($log);

            if ($row === null) {
                return null;
            }

            $waitingReturns = $row->document_type === CbmsInvoiceLog::DOCUMENT_BILL && $row->sale_id !== null
                ? app(CbmsLogResolution::class)->waitingReturnCount($row->sale_id)
                : 0;

            return [
                'log' => $this->detail($row),
                'resolvable' => in_array($row->status, self::RESOLVABLE_STATUSES, true),
                'waitingReturns' => $waitingReturns,
            ];
        });

        abort_if($data === null, 404);

        return Inertia::render('Central/Tenants/CbmsLogs/Show', [
            'tenant' => $this->tenantProps($tenant),
            'log' => $data['log'],
            'canRetry' => $data['resolvable'] && $this->isPlatformOwner(),
            'canMarkSent' => $data['resolvable'] && $this->isPlatformOwner(),
            'waitingReturns' => $data['waitingReturns'],
        ]);
    }

    /**
     * Person-triggered re-send of one 'failed' or 'needs_review' row. The
     * HTTP call to IRD runs synchronously here; CbmsSendService's claim is
     * the real guard against a concurrent send, the status check before it
     * only gives a clearer message.
     */
    public function retry(Tenant $tenant, int $log): RedirectResponse
    {
        $this->authorizePlatformOwner();

        if (! $tenant->databaseExists()) {
            return $this->missingDatabase($tenant);
        }

        $outcome = $this->runInTenant($tenant, function () use ($log): ?array {
            $row = CbmsInvoiceLog::query()->find($log);

            if ($row === null) {
                return null;
            }

            if (! in_array($row->status, self::RESOLVABLE_STATUSES, true)) {
                return [
                    'retried' => false,
                    'status' => (string) $row->status,
                    'message' => "Only failed or needs-review logs can be retried; this one is '{$row->status}'.",
                ];
            }

            $result = app(CbmsSendService::class)->retryFailed($log);

            if ($result === null) {
                return null;
            }

            return [
                'retried' => true,
                'status' => (string) $result->status,
                'message' => $this->retryMessage($result),
            ];
        });

        abort_if($outcome === null, 404);

        if ($outcome['retried']) {
            PlatformAdminActivityLog::record('cbms.retry', $tenant, [
                'log_id' => $log,
                'result' => $outcome['status'],
            ]);
        }

        $back = redirect()->route('central.tenants.cbms-logs.show', ['tenant' => $tenant, 'log' => $log]);

        // Only a real success is a status flash (the page toasts it green); every
        // other outcome - IRD said no, still needs review, waiting, refused - is
        // an error the page shows in its alert, never as a success.
        return $outcome['status'] === CbmsInvoiceLog::STATUS_SENT && $outcome['retried']
            ? $back->with('status', $outcome['message'])
            : $back->withErrors(['retry' => $outcome['message']]);
    }

    /**
     * "I checked the IRD portal; IRD already holds this document." See
     * CbmsLogResolution::markSent(). A row whose status changed meanwhile
     * comes back as a field error on 'note'.
     */
    public function markSent(Request $request, Tenant $tenant, int $log): RedirectResponse
    {
        $this->authorizePlatformOwner();

        $data = $request->validate([
            'note' => ['required', 'string', 'min:5', 'max:500'],
            'confirm' => ['accepted'],
        ]);

        if (! $tenant->databaseExists()) {
            return $this->missingDatabase($tenant);
        }

        $note = trim($data['note']);
        $adminLabel = $this->adminLabel();

        $adminId = auth('platform')->id();

        // Written inside markSent()'s tenant transaction, after the
        // conditional UPDATE: a failed audit insert rolls the mark back. The
        // audit table is central, so the insert names the central connection
        // explicitly (inside Tenant::run() the default connection is the
        // tenant's). The two databases cannot share one transaction; the audit
        // row commits first, so a mark can never exist without its audit row
        // (the reverse - an audit row for a mark whose tenant commit then
        // failed - needs a failed COMMIT and is the safer failure). Same
        // columns as PlatformAdminActivityLog::record() (created_at is not
        // fillable there either, so both take the column default).
        $recordAudit = function () use ($tenant, $log, $note, $adminId): void {
            PlatformAdminActivityLog::on((string) config('tenancy.database.central_connection'))->create([
                'platform_admin_id' => $adminId,
                'tenant_id' => $tenant->getTenantKey(),
                'action' => 'cbms.mark_sent',
                'metadata' => ['log_id' => $log, 'note' => $note],
            ]);
        };

        $outcome = $this->runInTenant($tenant, function () use ($log, $note, $adminLabel, $recordAudit): ?array {
            if (! CbmsInvoiceLog::query()->whereKey($log)->exists()) {
                return null;
            }

            try {
                $marked = app(CbmsLogResolution::class)->markSent($log, $note, $adminLabel, $recordAudit);
            } catch (DomainException $e) {
                return ['error' => $e->getMessage(), 'is_bill' => false];
            }

            return ['error' => null, 'is_bill' => $marked->document_type === CbmsInvoiceLog::DOCUMENT_BILL];
        });

        abort_if($outcome === null, 404);

        if ($outcome['error'] !== null) {
            return back()->withErrors(['note' => $outcome['error']]);
        }

        return redirect()
            ->route('central.tenants.cbms-logs.show', ['tenant' => $tenant, 'log' => $log])
            ->with('status', $outcome['is_bill']
                ? 'Marked as sent. Any credit notes waiting on this bill have been queued.'
                : 'Marked as sent.');
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private function runInTenant(Tenant $tenant, callable $callback): mixed
    {
        try {
            return $tenant->run($callback);
        } catch (Throwable $e) {
            // run() does not end tenancy when its callback throws; this is a
            // central request, so there is no previous tenant to restore.
            tenancy()->end();

            throw $e;
        }
    }

    private function missingDatabase(Tenant $tenant): RedirectResponse
    {
        return redirect()
            ->route('central.tenants.show', $tenant)
            ->with('status', "This tenant's database doesn't exist yet - use \"Re-provision database\" first.");
    }

    /**
     * Matches the document numbers (own, credit note, referenced bill) and the
     * buyer. '!' is the LIKE escape character so '%' and '_' typed by the
     * admin match literally on both MySQL and SQLite (a backslash escape is
     * not portable: SQLite has no default escape character).
     *
     * @param  Builder<CbmsInvoiceLog>  $query
     * @return Builder<CbmsInvoiceLog>
     */
    private function applySearch(Builder $query, string $search): Builder
    {
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';

        return $query->where(function (Builder $inner) use ($pattern): void {
            foreach (['invoice_number', 'credit_note_number', 'ref_invoice_number', 'buyer_name', 'buyer_pan'] as $column) {
                $inner->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$pattern]);
            }
        });
    }

    /**
     * One list row. Amounts are the Decimal cast's strings, never floats.
     *
     * @return array<string, mixed>
     */
    private function row(CbmsInvoiceLog $log): array
    {
        $isReturn = $log->document_type === CbmsInvoiceLog::DOCUMENT_BILL_RETURN;

        return [
            'id' => (int) $log->id,
            'document_type' => $log->document_type,
            'document_label' => $isReturn ? ($log->credit_note_number ?? $log->invoice_number) : $log->invoice_number,
            'invoice_number' => $log->invoice_number,
            'ref_invoice_number' => $log->ref_invoice_number,
            'invoice_date_bs' => $log->invoice_date_bs,
            'buyer_name' => $log->buyer_name,
            'buyer_pan' => $log->buyer_pan,
            'total_sales' => $log->total_sales,
            'status' => $log->status,
            'attempts' => (int) $log->attempts,
            'last_response_code' => $log->last_response_code,
            'error_message' => $log->error_message,
            'sent_at' => $log->sent_at?->toIso8601String(),
            'updated_at' => $log->updated_at?->toIso8601String(),
        ];
    }

    /**
     * The list row plus the full snapshot. request_payload is stored without
     * the CBMS credentials; they are stripped again here as a defence in
     * depth so a secret can never reach the browser.
     *
     * @return array<string, mixed>
     */
    private function detail(CbmsInvoiceLog $log): array
    {
        $payload = $log->request_payload;

        if (is_array($payload)) {
            unset($payload['password'], $payload['username']);
        } else {
            $payload = null;
        }

        return $this->row($log) + [
            'vat' => $log->vat,
            'taxable_sales_vat' => $log->taxable_sales_vat,
            'tax_exempted_sales' => $log->tax_exempted_sales,
            'export_sales' => $log->export_sales,
            'credit_note_number' => $log->credit_note_number,
            'credit_note_date_bs' => $log->credit_note_date_bs,
            'reason_for_return' => $log->reason_for_return,
            'seller_pan' => $log->seller_pan,
            'request_payload' => $payload,
            'response_body' => $log->response_body,
            'claimed_at' => $log->claimed_at?->toIso8601String(),
        ];
    }

    private function retryMessage(CbmsInvoiceLog $log): string
    {
        $detail = $log->error_message !== null && $log->error_message !== ''
            ? ' '.Str::limit($log->error_message, self::MAX_FLASH_DETAIL_LENGTH)
            : '';

        return match ($log->status) {
            CbmsInvoiceLog::STATUS_SENT => 'Sent to IRD.',
            CbmsInvoiceLog::STATUS_FAILED => 'Retry failed.'.$detail,
            CbmsInvoiceLog::STATUS_NEEDS_REVIEW => 'Still needs review.'.$detail,
            CbmsInvoiceLog::STATUS_PENDING => 'Back in the queue (e.g. waiting for the original bill to reach IRD first); it will be sent automatically.'.$detail,
            CbmsInvoiceLog::STATUS_SKIPPED => 'Skipped: the document is no longer posted (cancelled), so nothing was sent.',
            CbmsInvoiceLog::STATUS_SYNCING => 'Another process is sending this log right now; check again in a minute.',
            default => "Retry finished with status '{$log->status}'.",
        };
    }

    /**
     * Retry and mark-sent are compliance actions (mark-sent asserts that IRD
     * holds a document), so only a platform OWNER may run them (ird.md 16.14
     * known limits). Checked here as well as by any route middleware so the
     * rule holds whichever way the route is wired. 403 otherwise.
     */
    private function authorizePlatformOwner(): void
    {
        Gate::forUser(auth('platform')->user())->authorize('platform-owner');
    }

    private function isPlatformOwner(): bool
    {
        $admin = auth('platform')->user();

        return $admin instanceof PlatformAdmin && $admin->isOwner();
    }

    private function adminLabel(): string
    {
        $admin = auth('platform')->user();

        if (! $admin instanceof PlatformAdmin) {
            return 'a platform admin';
        }

        $name = trim((string) $admin->name);
        $email = trim((string) $admin->email);

        return match (true) {
            $name !== '' && $email !== '' => "{$name} ({$email})",
            $name !== '' => $name,
            $email !== '' => $email,
            default => 'a platform admin',
        };
    }

    /**
     * @return array{id: string, name: string|null}
     */
    private function tenantProps(Tenant $tenant): array
    {
        return [
            'id' => (string) $tenant->id,
            'name' => $tenant->company_name,
        ];
    }

    /**
     * @param  array<string, string>  $labels
     * @return list<array{value: string, label: string}>
     */
    private function options(array $labels): array
    {
        $options = [];

        foreach ($labels as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }
}
