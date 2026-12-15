<?php

use App\Enums\FiscalYearStatus;
use App\Models\CbmsInvoiceLog;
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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
 * Credit-note dating and cancellation under IRD e-billing (audit fixes):
 * the return date is normalised before it is compared with the sale date;
 * with IRD mode on a credit note cannot be dated before the latest credit
 * note already issued in its fiscal year (direct post and approval alike);
 * a credit note that was itself printed or reported to CBMS cannot be
 * cancelled; and PrintLog::record() survives a lost first-print race.
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-06-05 10:00:00');
});

afterEach(function () {
    tenancy()->end();
    Tenant::all()->each(fn (Tenant $tenant) => $tenant->delete());
});

function irdNoteTenant(string $domain, bool $irdMode = true): Tenant
{
    $tenant = Tenant::create(['company_name' => 'IRD Credit Note Co']);
    $tenant->domains()->create(['domain' => $domain]);

    $tenant->run(function () use ($irdMode) {
        FiscalYear::create(['name' => 'FY1', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => FiscalYearStatus::Open]);
        User::factory()->create(['email' => 'owner@example.com']);
        User::factory()->create(['email' => 'approver@example.com']);
        CompanySetting::current()->update(['ird_mode_enabled' => $irdMode]);
    });

    return $tenant;
}

function irdNoteOwner(string $email = 'owner@example.com'): User
{
    return User::query()->where('email', $email)->firstOrFail();
}

/**
 * An unprinted 2-unit, 100.00 non-VAT credit bill. Call inside $tenant->run().
 */
function irdNoteSale(string $date = '2026-05-01'): Sale
{
    $item = Item::factory()->create(['is_vatable' => false, 'is_stockable' => false]);

    return Sale::post(
        ['customer_id' => Customer::factory()->create()->id, 'invoice_type' => 'full', 'date' => $date, 'payment_mode' => 'credit'],
        [['item_id' => $item->id, 'quantity' => 2, 'rate' => '100.00', 'discount' => 0]],
        irdNoteOwner(),
    );
}

function irdNoteReturn(Sale $sale, string $date, string $quantity = '1'): SalesReturn
{
    return SalesReturn::post(
        ['sale_id' => $sale->id, 'date' => $date, 'reason' => 'Damaged'],
        [['sale_line_id' => $sale->lines()->value('id'), 'quantity' => $quantity]],
        irdNoteOwner(),
    );
}

test('an unpadded return date is normalised before it is compared with the sale date', function () {
    $tenant = irdNoteTenant('ird-note-unpadded.tenant-test', irdMode: false);

    $tenant->run(function () {
        $sale = irdNoteSale('2026-05-20');

        // As strings "2026-5-9" > "2026-05-20"; as dates it is earlier.
        expect(fn () => irdNoteReturn($sale, '2026-5-9'))
            ->toThrow(InvalidArgumentException::class, 'cannot be dated before its sale');

        $return = irdNoteReturn($sale, '2026-6-1');

        expect($return->date->format('Y-m-d'))->toBe('2026-06-01')
            ->and(DB::table('sales_returns')->where('id', $return->id)->value('date'))->toStartWith('2026-06-01');
    });
});

test('an impossible return date is refused', function () {
    $tenant = irdNoteTenant('ird-note-bad-date.tenant-test', irdMode: false);

    $tenant->run(function () {
        $sale = irdNoteSale();

        expect(fn () => irdNoteReturn($sale, '2026-02-30'))
            ->toThrow(InvalidArgumentException::class, 'not a valid date')
            ->and(fn () => irdNoteReturn($sale, 'yesterday'))
            ->toThrow(InvalidArgumentException::class, 'not a valid date');

        expect(SalesReturn::query()->count())->toBe(0);
    });
});

test('with IRD mode on a credit note cannot be dated before the latest credit note in the year', function () {
    $tenant = irdNoteTenant('ird-note-order.tenant-test');

    $tenant->run(function () {
        $first = irdNoteSale();
        $second = irdNoteSale();

        irdNoteReturn($first, '2026-06-03');

        $counts = [DB::table('sales_returns')->count(), DB::table('journal_vouchers')->count()];

        expect(fn () => irdNoteReturn($second, '2026-06-02'))
            ->toThrow(InvalidArgumentException::class, 'the latest credit note in this fiscal year is dated 2026-06-03');

        // Refused all-or-nothing: no row, no voucher, no burned number.
        expect([DB::table('sales_returns')->count(), DB::table('journal_vouchers')->count()])->toBe($counts);

        // Same day and later are fine, and the series stays gapless.
        $sameDay = irdNoteReturn($second, '2026-06-03');
        $later = irdNoteReturn($second, '2026-06-04');

        expect($sameDay->credit_note_number)->toBe('SR-2')
            ->and($later->credit_note_number)->toBe('SR-3');
    });
});

test('a cancelled credit note still sets the date floor', function () {
    $tenant = irdNoteTenant('ird-note-order-cancelled.tenant-test');

    $tenant->run(function () {
        $first = irdNoteSale();
        $second = irdNoteSale();

        // Unprinted note on an unprinted bill: cancellable in IRD mode.
        $note = irdNoteReturn($first, '2026-06-04');
        $note->cancel(irdNoteOwner(), 'Entered against the wrong bill');

        expect($note->fresh()->status)->toBe('cancelled')
            ->and(fn () => irdNoteReturn($second, '2026-06-01'))
            ->toThrow(InvalidArgumentException::class, 'must be issued in date order');
    });
});

test('with IRD mode off a credit note may still be dated before an earlier-issued one', function () {
    $tenant = irdNoteTenant('ird-note-order-off.tenant-test', irdMode: false);

    $tenant->run(function () {
        $first = irdNoteSale();
        $second = irdNoteSale();

        irdNoteReturn($first, '2026-06-03');
        $backDated = irdNoteReturn($second, '2026-06-02');

        expect($backDated->status)->toBe('posted');
    });
});

test('with IRD mode on approving a request dated before a later-issued credit note is refused', function () {
    $tenant = irdNoteTenant('ird-note-order-approve.tenant-test');

    $tenant->run(function () {
        $first = irdNoteSale();
        $second = irdNoteSale();

        $request = SalesReturn::request(
            ['sale_id' => $first->id, 'date' => '2026-06-02', 'reason' => 'Wrong size'],
            [['sale_line_id' => $first->lines()->value('id'), 'quantity' => '1']],
            irdNoteOwner(),
        );

        irdNoteReturn($second, '2026-06-04');

        expect(fn () => $request->approve(irdNoteOwner('approver@example.com')))
            ->toThrow(InvalidArgumentException::class, 'must be issued in date order');

        $fresh = $request->fresh();

        expect($fresh->status)->toBe('pending')
            ->and($fresh->journal_voucher_id)->toBeNull()
            ->and($fresh->credit_note_number)->toBeNull();
    });
});

test('with IRD mode on a printed credit note cannot be cancelled', function () {
    $tenant = irdNoteTenant('ird-note-cancel-printed.tenant-test');

    $tenant->run(function () {
        $note = irdNoteReturn(irdNoteSale(), '2026-06-05');

        expect($note->isFinalized())->toBeFalse();

        PrintLog::record($note, irdNoteOwner());

        expect($note->isFinalized())->toBeTrue()
            ->and(fn () => $note->cancel(irdNoteOwner(), 'Entered by mistake'))
            ->toThrow(InvalidArgumentException::class, 'has been printed or reported to the IRD');

        expect($note->fresh()->status)->toBe('posted');
    });
});

test('with IRD mode on a credit note already sent to CBMS cannot be cancelled', function () {
    $tenant = irdNoteTenant('ird-note-cancel-sent.tenant-test');

    $tenant->run(function () {
        $note = irdNoteReturn(irdNoteSale(), '2026-06-05');

        $existing = CbmsInvoiceLog::query()->where('sales_return_id', $note->id)->first();

        if ($existing !== null) {
            $existing->update(['status' => CbmsInvoiceLog::STATUS_SENT, 'sent_at' => now()]);
        } else {
            CbmsInvoiceLog::factory()->sent()->create([
                'document_type' => CbmsInvoiceLog::DOCUMENT_BILL_RETURN,
                'sales_return_id' => $note->id,
            ]);
        }

        expect(fn () => $note->cancel(irdNoteOwner(), 'Entered by mistake'))
            ->toThrow(InvalidArgumentException::class, 'has been printed or reported to the IRD');

        expect($note->fresh()->status)->toBe('posted');
    });
});

test('with IRD mode on an unprinted, unsent credit note on an unprinted bill is still cancellable', function () {
    $tenant = irdNoteTenant('ird-note-cancel-ok.tenant-test');

    $tenant->run(function () {
        $note = irdNoteReturn(irdNoteSale(), '2026-06-05');

        $note->cancel(irdNoteOwner(), 'Entered by mistake');

        expect($note->fresh()->status)->toBe('cancelled');
    });
});

test('a printed correction credit note still gets the correction refusal first', function () {
    $tenant = irdNoteTenant('ird-note-cancel-correction.tenant-test');

    $tenant->run(function () {
        $original = irdNoteSale('2026-06-05');
        PrintLog::record($original, irdNoteOwner());

        $note = SalesCorrectionService::cancelWithCreditNote($original, 'Customer returned all goods', irdNoteOwner());
        PrintLog::record($note, irdNoteOwner());

        expect(fn () => $note->cancel(irdNoteOwner(), 'Undo this credit note now'))
            ->toThrow(InvalidArgumentException::class, 'issued to correct or cancel an invoice');
    });
});

test('print log record retries once after losing a first-print race on the unique index', function () {
    $tenant = irdNoteTenant('ird-note-print-race.tenant-test', irdMode: false);

    $tenant->run(function () {
        $note = irdNoteReturn(irdNoteSale(), '2026-06-05');
        $raced = false;

        // Simulates a concurrent printer inserting copy 1 between this
        // attempt's max() read and its insert, once only.
        PrintLog::creating(function (PrintLog $log) use (&$raced): void {
            if ($raced) {
                return;
            }

            $raced = true;

            DB::table('print_logs')->insert([
                'printable_type' => $log->printable_type,
                'printable_id' => $log->printable_id,
                'copy_number' => $log->copy_number,
                'printed_by' => $log->printed_by,
                'printed_at' => now(),
            ]);
        });

        expect(PrintLog::record($note, irdNoteOwner()))->toBe(1)
            ->and($raced)->toBeTrue()
            ->and(PrintLog::copiesPrinted($note))->toBe(1)
            ->and(PrintLog::record($note, irdNoteOwner()))->toBe(2);
    });
});

test('print log record still surfaces a unique violation that persists past the retry', function () {
    $tenant = irdNoteTenant('ird-note-print-race-twice.tenant-test', irdMode: false);

    $tenant->run(function () {
        $note = irdNoteReturn(irdNoteSale(), '2026-06-05');

        PrintLog::creating(function (PrintLog $log): void {
            DB::table('print_logs')->insert([
                'printable_type' => $log->printable_type,
                'printable_id' => $log->printable_id,
                'copy_number' => $log->copy_number,
                'printed_by' => $log->printed_by,
                'printed_at' => now(),
            ]);
        });

        expect(fn () => PrintLog::record($note, irdNoteOwner()))
            ->toThrow(UniqueConstraintViolationException::class);

        expect(DB::table('print_logs')->count())->toBe(0);
    });
});
