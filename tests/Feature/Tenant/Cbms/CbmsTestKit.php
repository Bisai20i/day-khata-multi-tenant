<?php

namespace Tests\Feature\Tenant\Cbms;

use App\Enums\FiscalYearStatus;
use App\Models\CbmsInvoiceLog;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;

/**
 * Shared set-up for the CBMS and Schedule 5 feature tests in this folder,
 * following the tenant bootstrap of Reports/TaxBookDownloadTest.
 *
 * Time is frozen at AD 2026-06-10 10:00 (BS 2083-02-27, fiscal year
 * 2082/83 which runs to AD 2026-07-16), inside the tenant's open FY1
 * (2026-01-01 .. 2026-12-31), so documents dated "today" can be amended
 * (current BS month) and cancellation reversals land in the open year no
 * matter when the suite runs.
 *
 * Methods other than tenant() / freezeTime() must run inside the tenant's
 * context ($tenant->run()).
 */
final class CbmsTestKit
{
    public const TODAY = '2026-06-10';

    public const TODAY_BS_IRD = '2083.02.27';

    public const FISCAL_YEAR_BS = '2082.083';

    public const USERNAME = 'Test_CBMS';

    public const PASSWORD = 'test@321';

    public const SELLER_PAN = '999999999';

    public const OWNER_EMAIL = 'owner@example.com';

    public static function freezeTime(): void
    {
        Carbon::setTestNow(Carbon::parse(self::TODAY.' 10:00:00'));
    }

    /**
     * A provisioned tenant with an open fiscal year, an admin owner and
     * company settings that report to CBMS (IRD mode + CBMS on, seller PAN
     * and test credentials set). $settings overrides any of those columns.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function tenant(string $domain, array $settings = []): Tenant
    {
        $tenant = Tenant::create(['company_name' => 'Cbms Test Co']);
        $tenant->domains()->create(['domain' => $domain]);

        $tenant->run(function () use ($settings): void {
            FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
            User::factory()->create(['email' => self::OWNER_EMAIL, 'role_id' => Role::where('slug', 'admin')->value('id')]);

            CompanySetting::current()->update(array_merge([
                'pan_vat_number' => self::SELLER_PAN,
                'ird_mode_enabled' => true,
                'cbms_enabled' => true,
                'cbms_username' => self::USERNAME,
                'cbms_password' => self::PASSWORD,
                'cbms_sync_mode' => 'realtime',
            ], $settings));
        });

        return $tenant;
    }

    public static function owner(): User
    {
        return User::query()->where('email', self::OWNER_EMAIL)->firstOrFail();
    }

    /**
     * A one-line full tax invoice: 1 x $rate of a vatable service item, so
     * $rate 1000 gives taxable 1000.00, VAT 130.00, total 1130.00.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $customer
     */
    public static function postSale(array $data = [], string $rate = '1000', array $customer = []): Sale
    {
        $item = Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);
        $buyer = Customer::factory()->create(array_merge(['name' => 'Buyer One'], $customer));

        return Sale::post(
            array_merge([
                'customer_id' => $buyer->id,
                'invoice_type' => 'full',
                'date' => self::TODAY,
                'payment_mode' => 'credit',
            ], $data),
            [['item_id' => $item->id, 'quantity' => 1, 'rate' => $rate, 'discount' => 0]],
            self::owner(),
        );
    }

    /**
     * A posted credit note returning the whole (single) line of $sale.
     *
     * @param  array<string, mixed>  $data
     */
    public static function postReturn(Sale $sale, array $data = []): SalesReturn
    {
        return SalesReturn::post(
            array_merge(['sale_id' => $sale->id, 'date' => self::TODAY, 'reason' => 'Damaged goods'], $data),
            [['sale_line_id' => $sale->lines()->firstOrFail()->id, 'quantity' => 1]],
            self::owner(),
        );
    }

    public static function logFor(Sale|SalesReturn $document): ?CbmsInvoiceLog
    {
        return $document instanceof Sale
            ? CbmsInvoiceLog::query()->where('sale_id', $document->getKey())->first()
            : CbmsInvoiceLog::query()->where('sales_return_id', $document->getKey())->first();
    }

    /**
     * Put a log into an exact state without going through the services
     * (simulates another worker, an earlier run, or an IRD answer).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function forceLog(CbmsInvoiceLog $log, array $attributes): CbmsInvoiceLog
    {
        CbmsInvoiceLog::query()->whereKey($log->getKey())->update($attributes);

        return $log->fresh();
    }
}
