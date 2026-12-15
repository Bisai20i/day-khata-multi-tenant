<?php

use App\Enums\FiscalYearStatus;
use App\Models\ActivityLog;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Item;
use App\Models\PrintLog;
use App\Models\Sale;
use App\Models\SalesReturn;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Billing\SalesCorrectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
 * IRD corrections and credit-note cancellation (ird.md 16.9 D4/D7, 16.12
 * T-A3/T-A4/T-A6): SalesCorrectionService::correct() issues a 'correction'
 * credit note plus a replacement bill under a new number, cancelWithCreditNote()
 * a 'cancellation' credit note only; both are all-or-nothing and never touch
 * the original row. Unlinked returns are refused and IRD credit notes are
 * not cancellable while the mode is on.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-06-05 10:00:00');
});

afterEach(function () {
    tenancy()->end();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

function irdCorrectionTenant(string $domain, bool $irdMode = true): Tenant
{
    $tenant = Tenant::create(['company_name' => 'IRD Correction Co']);
    $tenant->domains()->create(['domain' => $domain]);

    $tenant->run(function () use ($irdMode) {
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        User::factory()->create(['email' => 'owner@example.com']);
        CompanySetting::current()->update(['ird_mode_enabled' => $irdMode]);
    });

    return $tenant;
}

function irdCorrectionOwner(): User
{
    return User::query()->where('email', 'owner@example.com')->firstOrFail();
}

/**
 * A 1000.00 + 13% VAT full invoice (total 1130.00), optionally printed.
 * Call inside $tenant->run().
 */
function irdCorrectionSale(string $paymentMode = 'credit', bool $printed = true): Sale
{
    $item = Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);

    $sale = Sale::post(
        ['customer_id' => Customer::factory()->create()->id, 'invoice_type' => 'full', 'date' => '2026-06-05', 'payment_mode' => $paymentMode],
        [['item_id' => $item->id, 'quantity' => 1, 'rate' => '1000.00', 'discount' => 0]],
        irdCorrectionOwner(),
    );

    if ($printed) {
        PrintLog::record($sale, irdCorrectionOwner());
    }

    return $sale;
}

/**
 * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
 */
function irdCorrectionPayload(Sale $sale, string $rate, ?int $itemId = null): array
{
    return [
        ['customer_id' => $sale->customer_id, 'invoice_type' => 'full', 'payment_mode' => 'credit'],
        [['item_id' => $itemId ?? $sale->lines()->value('item_id'), 'quantity' => 1, 'rate' => $rate, 'discount' => 0]],
    ];
}

/**
 * Raw row counts, read without any model scope.
 *
 * @return array<string, int>
 */
function irdCorrectionCounts(): array
{
    return [
        'sales' => DB::table('sales')->count(),
        'sales_returns' => DB::table('sales_returns')->count(),
        'journal_vouchers' => DB::table('journal_vouchers')->count(),
        'activity_logs' => DB::table('activity_logs')->count(),
    ];
}

test('a correction issues a full correction credit note and a replacement bill under a new number', function () {
    $tenant = irdCorrectionTenant('ird-correct-happy.tenant-test');

    $tenant->run(function () {
        $original = irdCorrectionSale();
        [$data, $lines] = irdCorrectionPayload($original, '900.00');

        ['credit_note' => $creditNote, 'replacement' => $replacement] = SalesCorrectionService::correct(
            $original, $data + ['date' => '2020-01-01'], $lines, 'Rate was entered wrongly', irdCorrectionOwner(),
        );

        expect($creditNote->credit_note_kind)->toBe('correction')
            ->and($creditNote->status)->toBe('posted')
            ->and($creditNote->sale_id)->toBe($original->id)
            ->and($creditNote->taxable_amount)->toBe('1000.00')
            ->and($creditNote->vat_amount)->toBe('130.00')
            ->and($creditNote->total)->toBe('1130.00')
            ->and($creditNote->reason)->toContain('Rate was entered wrongly');

        // The caller's date is ignored: the replacement is dated today.
        expect($replacement->replaces_sale_id)->toBe($original->id)
            ->and($replacement->status)->toBe('posted')
            ->and($replacement->invoice_number)->not->toBe($original->invoice_number)
            ->and($replacement->date->toDateString())->toBe('2026-06-05')
            ->and($replacement->taxable_amount)->toBe('900.00')
            ->and($replacement->vat_amount)->toBe('117.00')
            ->and($replacement->total)->toBe('1017.00')
            ->and($original->fresh()->replacement->id)->toBe($replacement->id);

        $log = ActivityLog::query()
            ->where('action', 'corrected')
            ->where('subject_type', $original->getMorphClass())
            ->where('subject_id', $original->id)
            ->sole();

        expect($log->changes['replacement_sale_id'])->toBe($replacement->id)
            ->and($log->changes['credit_note_id'])->toBe($creditNote->id)
            ->and($log->changes['reason'])->toBe('Rate was entered wrongly');
    });
});

test('a correction leaves the original bill row exactly as it was issued', function () {
    $tenant = irdCorrectionTenant('ird-correct-untouched.tenant-test');

    $tenant->run(function () {
        $original = irdCorrectionSale();
        $before = Sale::query()->findOrFail($original->id)->getAttributes();
        [$data, $lines] = irdCorrectionPayload($original, '900.00');

        SalesCorrectionService::correct($original, $data, $lines, 'Rate was entered wrongly', irdCorrectionOwner());

        $after = Sale::query()->findOrFail($original->id);

        expect($after->getAttributes())->toBe($before)
            ->and($after->status)->toBe('posted')
            ->and($after->total)->toBe('1130.00')
            ->and(ActivityLog::query()
                ->where('action', 'updated')
                ->where('subject_type', $original->getMorphClass())
                ->where('subject_id', $original->id)
                ->exists())->toBeFalse();
    });
});

test('a correction is all-or-nothing: a refused replacement rolls the credit note back too', function () {
    $tenant = irdCorrectionTenant('ird-correct-atomic.tenant-test');

    $tenant->run(function () {
        $original = irdCorrectionSale();
        $countsBefore = irdCorrectionCounts();
        // The unknown item is only rejected inside Sale::post(), i.e. after
        // the credit note has already been written in the same transaction.
        [$data, $lines] = irdCorrectionPayload($original, '900.00', itemId: 999999);

        expect(fn () => SalesCorrectionService::correct($original, $data, $lines, 'Rate was entered wrongly', irdCorrectionOwner()))
            ->toThrow(InvalidArgumentException::class, 'Unknown item [999999]');

        expect(irdCorrectionCounts())->toBe($countsBefore)
            ->and(SalesReturn::query()->exists())->toBeFalse()
            ->and(Sale::query()->where('replaces_sale_id', $original->id)->exists())->toBeFalse()
            ->and(SalesCorrectionService::blockers($original->fresh()))->toBe([]);
    });
});

test('a correction or credit-note cancellation needs a reason of at least 10 characters', function () {
    $tenant = irdCorrectionTenant('ird-correct-reason.tenant-test');

    $tenant->run(function () {
        $original = irdCorrectionSale();
        $countsBefore = irdCorrectionCounts();
        [$data, $lines] = irdCorrectionPayload($original, '900.00');

        expect(fn () => SalesCorrectionService::correct($original, $data, $lines, ' short ', irdCorrectionOwner()))
            ->toThrow(InvalidArgumentException::class, 'at least 10 characters')
            ->and(fn () => SalesCorrectionService::cancelWithCreditNote($original, '', irdCorrectionOwner()))
            ->toThrow(InvalidArgumentException::class, 'A reason is required');

        expect(irdCorrectionCounts())->toBe($countsBefore);
    });
});

test('a bill that has already been replaced cannot be corrected a second time', function () {
    $tenant = irdCorrectionTenant('ird-correct-twice.tenant-test');

    $tenant->run(function () {
        $original = irdCorrectionSale();
        [$data, $lines] = irdCorrectionPayload($original, '900.00');
        SalesCorrectionService::correct($original, $data, $lines, 'Rate was entered wrongly', irdCorrectionOwner());

        expect(implode(' ', SalesCorrectionService::blockers($original->fresh())))
            ->toContain('already been replaced');

        expect(fn () => SalesCorrectionService::correct($original, $data, $lines, 'Second attempt at fixing', irdCorrectionOwner()))
            ->toThrow(InvalidArgumentException::class, 'already been replaced');

        expect(Sale::query()->count())->toBe(2)
            ->and(SalesReturn::query()->count())->toBe(1);
    });
});

test('the correction flow refuses an unprinted bill and is unavailable with IRD mode off', function () {
    $tenant = irdCorrectionTenant('ird-correct-gates.tenant-test');

    $tenant->run(function () {
        $unprinted = irdCorrectionSale(printed: false);
        [$data, $lines] = irdCorrectionPayload($unprinted, '900.00');

        expect(fn () => SalesCorrectionService::correct($unprinted, $data, $lines, 'Rate was entered wrongly', irdCorrectionOwner()))
            ->toThrow(InvalidArgumentException::class, 'has not been printed yet');

        $printed = irdCorrectionSale();
        CompanySetting::current()->update(['ird_mode_enabled' => false]);

        expect(fn () => SalesCorrectionService::cancelWithCreditNote($printed, 'Buyer refused the delivery', irdCorrectionOwner()))
            ->toThrow(InvalidArgumentException::class, 'IRD e-billing mode is off');

        expect(SalesReturn::query()->count())->toBe(0);
    });
});

test('cancel with credit note refunds a cash bill through its own payment and keeps the bill posted', function () {
    $tenant = irdCorrectionTenant('ird-cancel-credit-note.tenant-test');

    $tenant->run(function () {
        $original = irdCorrectionSale(paymentMode: 'cash');
        $before = Sale::query()->findOrFail($original->id)->getAttributes();

        $creditNote = SalesCorrectionService::cancelWithCreditNote($original, '  Buyer refused the delivery  ', irdCorrectionOwner());

        expect($creditNote->credit_note_kind)->toBe('cancellation')
            ->and($creditNote->status)->toBe('posted')
            ->and($creditNote->total)->toBe('1130.00')
            ->and($creditNote->refund_cash_amount)->toBe('1130.00')
            ->and($creditNote->refund_journal_voucher_id)->not->toBeNull()
            ->and(Sale::query()->count())->toBe(1)
            ->and(Sale::query()->findOrFail($original->id)->getAttributes())->toBe($before);

        $log = ActivityLog::query()->where('action', 'cancelled_by_credit_note')->sole();

        expect($log->subject_id)->toBe($original->id)
            ->and($log->changes['reason'])->toBe('Buyer refused the delivery');

        // Fully credited now: nothing left to cancel or correct.
        expect(fn () => SalesCorrectionService::cancelWithCreditNote($original, 'Second cancellation try', irdCorrectionOwner()))
            ->toThrow(InvalidArgumentException::class, 'fully credited');
    });
});

test('with IRD mode on an unlinked sales return is refused', function () {
    $tenant = irdCorrectionTenant('ird-unlinked-return.tenant-test');

    $tenant->run(function () {
        $item = Item::factory()->create(['is_vatable' => true, 'is_stockable' => false]);
        $customer = Customer::factory()->create();

        expect(fn () => SalesReturn::postUnlinked(
            ['customer_id' => $customer->id, 'date' => '2026-06-05', 'reason' => 'Goods came back'],
            [['item_id' => $item->id, 'quantity' => '1', 'rate' => '100.00']],
            irdCorrectionOwner(),
        ))->toThrow(InvalidArgumentException::class, 'without an original invoice are not allowed');

        expect(SalesReturn::query()->count())->toBe(0);
    });
});

test('with IRD mode on a correction credit note cannot be cancelled', function () {
    $tenant = irdCorrectionTenant('ird-correct-note-cancel.tenant-test');

    $tenant->run(function () {
        $original = irdCorrectionSale();
        [$data, $lines] = irdCorrectionPayload($original, '900.00');
        ['credit_note' => $creditNote] = SalesCorrectionService::correct($original, $data, $lines, 'Rate was entered wrongly', irdCorrectionOwner());

        expect(fn () => $creditNote->cancel(irdCorrectionOwner(), 'Undo the correction note'))
            ->toThrow(InvalidArgumentException::class, 'cannot be cancelled');

        expect($creditNote->fresh()->status)->toBe('posted')
            ->and($creditNote->fresh()->reversal_journal_voucher_id)->toBeNull();
    });
});

test('a correction or cancellation credit note stays uncancellable after IRD mode is switched off', function () {
    $tenant = irdCorrectionTenant('ird-correct-note-cancel-mode-off.tenant-test');

    $tenant->run(function () {
        $corrected = irdCorrectionSale();
        [$data, $lines] = irdCorrectionPayload($corrected, '900.00');
        ['credit_note' => $correctionNote] = SalesCorrectionService::correct($corrected, $data, $lines, 'Rate was entered wrongly', irdCorrectionOwner());

        $cancelled = irdCorrectionSale();
        $cancellationNote = SalesCorrectionService::cancelWithCreditNote($cancelled, 'Customer returned all goods', irdCorrectionOwner());

        CompanySetting::current()->update(['ird_mode_enabled' => false]);

        foreach ([$correctionNote, $cancellationNote] as $note) {
            expect($note->fresh()->credit_note_kind)->not->toBeNull()
                ->and(fn () => $note->cancel(irdCorrectionOwner(), 'Undo this credit note now'))
                ->toThrow(InvalidArgumentException::class, 'cannot be cancelled');

            expect($note->fresh()->status)->toBe('posted')
                ->and($note->fresh()->reversal_journal_voucher_id)->toBeNull();
        }
    });
});

test('an ordinary return against a printed bill is not cancellable with IRD mode on, and is again once the mode is off', function () {
    $tenant = irdCorrectionTenant('ird-return-cancel.tenant-test');

    $tenant->run(function () {
        $original = irdCorrectionSale();
        $return = SalesReturn::post(
            ['sale_id' => $original->id, 'date' => '2026-06-05', 'reason' => 'Damaged'],
            [['sale_line_id' => $original->lines()->value('id'), 'quantity' => '1']],
            irdCorrectionOwner(),
        );

        expect($return->credit_note_kind)->toBeNull();

        expect(fn () => $return->cancel(irdCorrectionOwner(), 'Entered by mistake'))
            ->toThrow(InvalidArgumentException::class, 'against a printed invoice cannot be cancelled');

        expect($return->fresh()->status)->toBe('posted');

        CompanySetting::current()->update(['ird_mode_enabled' => false]);

        $return->cancel(irdCorrectionOwner(), 'Entered by mistake');

        expect($return->fresh()->status)->toBe('cancelled');
    });
});
