<?php

namespace App\Support\Billing;

use App\Models\ActivityLog;
use App\Models\CompanySetting;
use App\Models\Item;
use App\Models\Sale;
use App\Models\SaleReturnLine;
use App\Models\SalesReturn;
use App\Models\User;
use App\Support\Branches\BranchContext;
use App\Support\Money\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The IRD correction and cancellation path for an issued sales invoice
 * (ird.md section 5, decisions D2, D3, D7).
 *
 * Under IRD e-billing rules an invoice that has been issued - printed at
 * least once, or sent to the IRD (Sale::isFinalized()) - is never edited or
 * deleted. It stays exactly as issued, in status 'posted', and is offset by
 * a full-value credit note against it:
 *
 * - a cancellation is just that credit note ('cancellation' kind), refunding
 *   whatever the sale itself collected through its own payment split;
 * - a correction is that credit note ('correction' kind) followed by a NEW
 *   invoice, dated today, under the next number of the normal series, linked
 *   back through `replaces_sale_id`. The replacement's buyer, payment and
 *   lines come from the corrected entry form, so a wrong buyer can be put
 *   right too.
 *
 * The original row is never updated, so the activity-log observer never
 * sees it; an explicit ActivityLog row on the original records what was
 * issued against it and why.
 *
 * Both entry points run in one transaction with the original sale's row
 * locked (receipts, returns, amend() and print() lock the same row), so the
 * blockers are re-checked against a state nobody can change underneath, and
 * the credit note and the replacement are all-or-nothing. Every item either
 * posting touches is locked next, ascending id (lockItems()), before any
 * fiscal-year lock, keeping the posting lock order of Item::lockForStockOut().
 */
final class SalesCorrectionService
{
    private const REASON_MIN = 10;

    private const REASON_MAX = 500;

    /** sales_returns.reason is a VARCHAR(255). */
    private const CREDIT_NOTE_REASON_MAX = 255;

    /**
     * Plain-English reasons $sale cannot be corrected or cancelled by credit
     * note right now; empty when it can. A closed or missing fiscal year for
     * today is not listed here: the credit note posting refuses it with its
     * own message.
     *
     * Read outside the branch access scope, as Sale::editBlockers() does: a
     * return or receipt filed in a branch the user cannot see must still
     * block.
     *
     * @return list<string>
     */
    public static function blockers(Sale $sale): array
    {
        if (! CompanySetting::irdModeEnabled()) {
            return ['IRD e-billing mode is off, so this bill is edited or cancelled directly, not by credit note.'];
        }

        if ($sale->status === 'cancelled') {
            return ['This sale has been cancelled.'];
        }

        if ($sale->status !== 'posted') {
            return ['Only a posted sale can be corrected or cancelled by credit note.'];
        }

        if (! $sale->isFinalized()) {
            return ['This invoice has not been printed yet. Edit or cancel it directly instead.'];
        }

        return BranchContext::unrestricted(function () use ($sale): array {
            $blockers = [];

            if ($sale->replacement()->exists()) {
                $blockers[] = 'This invoice has already been replaced by a corrected invoice.';
            }

            $hasPendingReturn = SalesReturn::query()
                ->where('status', 'pending')
                ->where(fn ($query) => $query
                    ->where('sale_id', $sale->getKey())
                    ->orWhereIn('id', SaleReturnLine::query()
                        ->whereIn('sale_line_id', $sale->lines()->select('id'))
                        ->select('sales_return_id')))
                ->exists();

            if ($hasPendingReturn) {
                $blockers[] = 'This sale has a pending return request against it. Approve or reject it first.';
            }

            if ($sale->receiptAllocations()
                ->whereHas('receipt', fn ($query) => $query->where('status', '!=', 'cancelled'))
                ->exists()) {
                $blockers[] = 'This sale has a payment received against it.';
            }

            // A negative (adjustment) line, SAL-03, put stock back in when the
            // sale posted, but a credit note never returns it (it is not
            // returnable), while a replacement would issue it again, so the
            // stock would drift.
            if ($sale->lines()
                ->where(fn ($query) => $query->where('quantity', '<', 0)->orWhere('line_total', '<', 0))
                ->exists()) {
                $blockers[] = 'This invoice contains an adjustment (negative quantity) line, which a credit note cannot reverse. Correct it with a manual sales return or stock adjustment.';
            }

            if (! self::hasReturnableQuantity($sale)) {
                $blockers[] = 'This sale has already been fully credited, so there is nothing left to credit.';
            }

            return $blockers;
        });
    }

    /**
     * Cancels an issued invoice by a full-value 'cancellation' credit note.
     * The invoice itself stays posted; the credit note offsets it.
     *
     * @throws InvalidArgumentException When a blocker applies, the reason is invalid, or the credit note is refused.
     * @throws AuthorizationException When the actor may not cancel sales or post into the year.
     */
    public static function cancelWithCreditNote(Sale $sale, string $reason, User $actor): SalesReturn
    {
        if (! $actor->can('sales.cancel')) {
            throw new AuthorizationException('You do not have permission to cancel sales.');
        }

        $creditNote = DB::transaction(function () use ($sale, $reason, $actor): SalesReturn {
            $original = self::lockAndCheck($sale);
            self::lockItems($original);
            $reason = self::validatedReason($reason);

            $creditNote = self::postCreditNote($original, 'cancellation', "Cancellation of invoice {$original->invoice_number}: {$reason}", $actor);

            ActivityLog::record(
                'cancelled_by_credit_note',
                $original,
                "Invoice {$original->invoice_number} cancelled by credit note {$creditNote->documentNumber()}. Reason: {$reason}",
                [
                    'credit_note_id' => $creditNote->id,
                    'credit_note_number' => $creditNote->documentNumber(),
                    'reason' => $reason,
                    'actor_id' => $actor->id,
                ],
                null,
                $actor->id,
            );

            return $creditNote;
        });

        return self::reload($creditNote);
    }

    /**
     * Corrects an issued invoice: a full-value 'correction' credit note
     * against it, then a replacement invoice dated today under a brand-new
     * number from the normal series. Any `date`, `replaces_sale_id` or
     * `edit_count` in $data is ignored. `is_export` is taken from $data when
     * sent, else carried over from the original bill.
     *
     * @param  array<string, mixed>  $data  Same shape as Sale::post()'s $data.
     * @param  array<int, array<string, mixed>>  $lines  Same shape as Sale::post()'s $lines.
     * @return array{credit_note: SalesReturn, replacement: Sale}
     *
     * @throws InvalidArgumentException When a blocker applies, the reason is invalid, or either posting is refused.
     * @throws AuthorizationException When the actor may not correct sales or post into the year.
     */
    public static function correct(Sale $sale, array $data, array $lines, string $reason, User $actor): array
    {
        if (! $actor->can('sales.correct')) {
            throw new AuthorizationException('You do not have permission to correct issued sales bills.');
        }

        [$creditNote, $replacement] = DB::transaction(function () use ($sale, $data, $lines, $reason, $actor): array {
            $original = self::lockAndCheck($sale);
            self::lockItems($original, $lines);
            $reason = self::validatedReason($reason);

            $creditNote = self::postCreditNote($original, 'correction', "Correction of invoice {$original->invoice_number}: {$reason}", $actor);

            $replacement = Sale::post(
                array_merge(
                    array_diff_key($data, array_flip(['date', 'replaces_sale_id', 'edit_count'])),
                    [
                        'date' => now()->toDateString(),
                        'replaces_sale_id' => $original->id,
                        // Export flag (IRD D5): the corrected form's value
                        // when sent (a correction may fix a wrong flag),
                        // else carried over from the original bill.
                        'is_export' => $data['is_export'] ?? (bool) $original->is_export,
                    ],
                ),
                $lines,
                $actor,
            );

            ActivityLog::record(
                'corrected',
                $original,
                "Invoice {$original->invoice_number} corrected by credit note {$creditNote->documentNumber()} and replacement invoice {$replacement->invoice_number}. Reason: {$reason}",
                [
                    'credit_note_id' => $creditNote->id,
                    'credit_note_number' => $creditNote->documentNumber(),
                    'replacement_sale_id' => $replacement->id,
                    'replacement_invoice_number' => $replacement->invoice_number,
                    'reason' => $reason,
                    'actor_id' => $actor->id,
                ],
                null,
                $actor->id,
            );

            return [$creditNote, $replacement];
        });

        return [
            'credit_note' => self::reload($creditNote),
            'replacement' => self::reload($replacement),
        ];
    }

    /**
     * Re-reads the original under a row lock and re-checks blockers() against
     * that locked state.
     *
     * @throws InvalidArgumentException When any blocker applies.
     */
    private static function lockAndCheck(Sale $sale): Sale
    {
        /** @var Sale $original */
        $original = BranchContext::unrestricted(
            fn () => Sale::query()->whereKey($sale->getKey())->lockForUpdate()->firstOrFail()
        );

        if (($blockers = self::blockers($original)) !== []) {
            throw new InvalidArgumentException(implode(' ', $blockers));
        }

        return $original;
    }

    /**
     * Locks, ascending by id, every item the whole operation will touch: the
     * original's lines (the credit note brings them back into stock) plus
     * the replacement's `$lines[*]['item_id']` (it takes them out again).
     * Taken right after the sale row and before either posting reaches the
     * fiscal year, so the posting lock order (Item::lockForStockOut(): sale
     * row, items ascending, fiscal year) holds for the operation as a whole
     * and the per-posting item locks that follow are no-ops. A no-op on
     * SQLite; verified by review.
     *
     * @param  array<int, array<string, mixed>>  $lines  The replacement's lines, if any.
     */
    private static function lockItems(Sale $original, array $lines = []): void
    {
        $itemIds = BranchContext::unrestricted(
            fn (): array => $original->lines()->whereNotNull('item_id')->pluck('item_id')->all()
        );

        foreach ($lines as $line) {
            $itemId = is_array($line) ? ($line['item_id'] ?? null) : null;

            if (is_numeric($itemId) && (int) $itemId > 0) {
                $itemIds[] = (int) $itemId;
            }
        }

        Item::lockForStockOut($itemIds);
    }

    /**
     * Same rules and wording style as Sale::cancel(), with the IRD-mode
     * minimum length.
     *
     * @throws InvalidArgumentException
     */
    private static function validatedReason(string $reason): string
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('A reason is required to correct or cancel an issued invoice.');
        }

        if (mb_strlen($reason) < self::REASON_MIN) {
            throw new InvalidArgumentException('The reason must be at least '.self::REASON_MIN.' characters long.');
        }

        if (mb_strlen($reason) > self::REASON_MAX) {
            throw new InvalidArgumentException('The reason may not be longer than '.self::REASON_MAX.' characters.');
        }

        return $reason;
    }

    /**
     * Posts the full-value credit note for whatever is still returnable on
     * $original, refunding through the sale's own payment split. Prior
     * partial returns are already netted out by fullCreditLines().
     */
    private static function postCreditNote(Sale $original, string $kind, string $reason, User $actor): SalesReturn
    {
        if (mb_strlen($reason) > self::CREDIT_NOTE_REASON_MAX) {
            $reason = mb_substr($reason, 0, self::CREDIT_NOTE_REASON_MAX - 3).'...';
        }

        return SalesReturn::post([
            'sale_id' => $original->id,
            'date' => now()->toDateString(),
            'reason' => $reason,
            'credit_note_kind' => $kind,
            'refund_full_credit' => true,
        ], SalesReturn::fullCreditLines($original), $actor);
    }

    /**
     * Whether any PAID quantity of $sale is still returnable - the same test
     * SalesReturn::fullCreditLines() applies, which skips a line whose paid
     * quantity is fully returned even if bonus units remain. Counting bonus
     * here would let a bonus-only leftover pass blockers() and then fail the
     * posting with "Nothing on this invoice is left to credit.".
     * Callers run this inside BranchContext::unrestricted().
     */
    private static function hasReturnableQuantity(Sale $sale): bool
    {
        foreach (SalesReturn::returnableLines($sale) as $line) {
            if (Quantity::of($line['remaining'])->isPositive()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template TModel of Sale|SalesReturn
     *
     * @param  TModel  $model
     * @return TModel
     */
    private static function reload(Sale|SalesReturn $model): Sale|SalesReturn
    {
        return BranchContext::unrestricted(fn () => $model->fresh()) ?? $model;
    }
}
