<?php

namespace App\Console\Commands\Cbms;

use App\Enums\TenantStatus;
use App\Models\CbmsInvoiceLog;
use App\Models\CompanySetting;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\Tenant;
use App\Support\Branches\BranchContext;
use App\Support\Cbms\CbmsInvoiceService;
use App\Support\Cbms\CbmsSendService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Base for the cbms:* commands: loops the active tenants the same way
 * backups:run-daily does, skips any tenant that does not report to CBMS
 * (ird_mode_enabled AND cbms_enabled), and runs runForTenant() inside the
 * tenant's context. One tenant's failure is reported and the loop continues;
 * the command exits non-zero only if a tenant threw (or a single document
 * could not be queued). A document that ends failed/needs_review is data, not
 * a command failure - it shows up as a count in the tenant's summary line.
 *
 * Every concrete command must declare a `{--tenant=}` option in its
 * signature; it restricts the run to one tenant id.
 *
 * Also holds the pieces shared by cbms:retry-failed and cbms:sync-nightly.
 */
abstract class CbmsTenantCommand extends Command
{
    /**
     * Single documents that could not be queued across the whole run.
     */
    private int $documentErrors = 0;

    /**
     * Runs inside the tenant's context, for a tenant that reports to CBMS.
     * A string is printed as is; an array is printed as "key=value, ...".
     *
     * @return string|array<string, int|string>
     */
    abstract protected function runForTenant(): string|array;

    /**
     * Validate the command's own options once, before any tenant is touched.
     * Print the reason and return false to abort with a failure exit code.
     */
    protected function validateInput(): bool
    {
        return true;
    }

    public function handle(): int
    {
        if (! $this->validateInput()) {
            return self::FAILURE;
        }

        $failures = 0;
        $this->documentErrors = 0;

        $query = Tenant::query()->where('status', TenantStatus::Active);
        $onlyTenant = $this->option('tenant');

        if (is_string($onlyTenant) && $onlyTenant !== '') {
            $query->whereKey($onlyTenant);

            if (! $query->exists()) {
                $this->error("Tenant {$onlyTenant} was not found or is not active.");

                return self::FAILURE;
            }
        }

        $query->each(function (Tenant $tenant) use (&$failures): void {
            try {
                $result = $tenant->run(fn () => $this->runIfEnabled());
                $this->printResult($tenant, $result);
            } catch (Throwable $e) {
                // run() does not end tenancy when its callback throws.
                tenancy()->end();
                report($e);
                $failures++;
                $this->error("Tenant {$tenant->getTenantKey()}: {$this->getName()} failed - {$e->getMessage()}");
            }
        });

        return $failures === 0 && $this->documentErrors === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Null means "CBMS reporting is off for this tenant".
     *
     * @return string|array<string, int|string>|null
     */
    private function runIfEnabled(): string|array|null
    {
        if (! app(CbmsInvoiceService::class)->isEnabledFor(CompanySetting::current())) {
            return null;
        }

        return $this->runForTenant();
    }

    /**
     * @param  string|array<string, int|string>|null  $result
     */
    private function printResult(Tenant $tenant, string|array|null $result): void
    {
        $label = "Tenant {$tenant->getTenantKey()}";

        if ($result === null) {
            $this->line("{$label}: skipped, CBMS reporting is not enabled.");

            return;
        }

        if (is_string($result)) {
            $this->info("{$label}: {$result}");

            return;
        }

        $parts = [];

        foreach ($result as $key => $value) {
            $parts[] = "{$key}={$value}";
        }

        $line = "{$label}: ".implode(', ', $parts);
        $needsAttention = (int) ($result['failed'] ?? 0) + (int) ($result['needs_review'] ?? 0) > 0;

        $needsAttention ? $this->warn($line) : $this->info($line);
    }

    /**
     * Read a strictly positive integer option; null (with an error printed)
     * when it is not one.
     */
    protected function positiveIntOption(string $name): ?int
    {
        $value = filter_var($this->option($name), FILTER_VALIDATE_INT);

        if ($value === false || $value < 1) {
            $this->error("--{$name} must be a whole number of at least 1.");

            return null;
        }

        return $value;
    }

    /**
     * Safety net for the post-commit hooks: queue posted sales and sales
     * returns that have no cbms_invoice_logs row yet (hook failed, or CBMS was
     * switched on after they were posted). Only documents from the last
     * $sinceDays days - never the whole history. The "has a log?" check is a
     * NOT EXISTS inside the paged query, so there is no per-row lookup.
     *
     * Both use created_at. updated_at would also catch an old posted return
     * touched later (e.g. a refund voucher link) and send it to IRD; the
     * hooks are the primary path, so a return approved long after it was
     * created and missed by its hook is left for a manual retry.
     *
     * @return array{bills_queued: int, returns_queued: int}
     */
    protected function queueMissing(int $sinceDays): array
    {
        $cutoff = now()->subDays($sinceDays);
        $invoices = app(CbmsInvoiceService::class);
        $counts = ['bills_queued' => 0, 'returns_queued' => 0];

        BranchContext::unrestricted(function () use ($cutoff, $invoices, &$counts): void {
            $logs = (new CbmsInvoiceLog)->getTable();

            Sale::query()
                ->where('status', 'posted')
                ->where('created_at', '>=', $cutoff)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from($logs)->whereColumn("{$logs}.sale_id", (new Sale)->getQualifiedKeyName()))
                ->chunkById(200, function ($sales) use ($invoices, &$counts): void {
                    foreach ($sales as $sale) {
                        try {
                            if ($invoices->queueInvoice($sale)?->wasRecentlyCreated) {
                                $counts['bills_queued']++;
                            }
                        } catch (Throwable $e) {
                            $this->documentFailed($e, "sale {$sale->getKey()}");
                        }
                    }
                });

            SalesReturn::query()
                ->where('status', 'posted')
                ->where('created_at', '>=', $cutoff)
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from($logs)->whereColumn("{$logs}.sales_return_id", (new SalesReturn)->getQualifiedKeyName()))
                ->chunkById(200, function ($returns) use ($invoices, &$counts): void {
                    foreach ($returns as $return) {
                        try {
                            if ($invoices->queueBillReturn($return)?->wasRecentlyCreated) {
                                $counts['returns_queued']++;
                            }
                        } catch (Throwable $e) {
                            $this->documentFailed($e, "sales return {$return->getKey()}");
                        }
                    }
                });
        });

        return $counts;
    }

    /**
     * One document failing to queue must not stop the others.
     */
    private function documentFailed(Throwable $e, string $what): void
    {
        report($e);
        $this->documentErrors++;
        $this->error("Could not queue {$what} for CBMS - {$e->getMessage()}");
    }

    /**
     * The "put failures back in the queue" step shared by cbms:retry-failed
     * and cbms:sync-nightly: stale claims go failed (never auto-resent), then
     * transport failures under the attempt cap and credentials-missing
     * failures (once credentials exist) go back to pending.
     *
     * @return array{stale_recovered: int, requeued_unreachable: int, requeued_credentials: int}
     */
    protected function recoverAndRequeue(): array
    {
        $sender = app(CbmsSendService::class);

        return [
            'stale_recovered' => $sender->recoverStaleClaims(),
            'requeued_unreachable' => $sender->requeueRetryable(),
            'requeued_credentials' => $this->requeueCredentialsMissing(),
        ];
    }

    /**
     * Rows that failed only because the company had no usable CBMS login go
     * back to pending, but only once credentialsFor() now returns one. One
     * conditional UPDATE: only 'failed' rows with the marker prefix, so a row
     * claimed or finished meanwhile is never touched.
     */
    protected function requeueCredentialsMissing(): int
    {
        if (app(CbmsInvoiceService::class)->credentialsFor(CompanySetting::current()) === null) {
            return 0;
        }

        return CbmsInvoiceLog::query()
            ->where('status', CbmsInvoiceLog::STATUS_FAILED)
            ->where('error_message', 'like', CbmsSendService::CREDENTIALS_MISSING_MARKER.'%')
            ->update([
                'status' => CbmsInvoiceLog::STATUS_PENDING,
                'error_message' => null,
            ]);
    }
}
