<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * One row per print of one document (contract C9).
 *
 * Nepali IRD practice treats the first print of an invoice or a credit/debit
 * note as the original and every later print as a copy that must be stamped
 * "Copy of Original" on the face of the paper. This table is what lets the
 * PDF know which one it is, and it doubles as the audit trail behind the
 * Print Log report: who reprinted which bill, and when.
 *
 * Append-only. Nothing in this app updates or deletes a row here, which is
 * why there are no Eloquent timestamps - `printed_at` is the only time that
 * means anything. The model enforces it: saving an existing row or deleting
 * one throws. (Query-builder mass updates/deletes bypass model events, and the
 * `printed_by` FK's ON DELETE SET NULL is applied by the database, so a user
 * being deleted still works.)
 */
#[Fillable(['printable_type', 'printable_id', 'copy_number', 'printed_by', 'printed_at', 'ip_address', 'method'])]
class PrintLog extends Model
{
    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new \LogicException('Print log rows are append-only under IRD rules 6(च) and cannot be updated.');
        });

        static::deleting(function (): never {
            throw new \LogicException('Print log rows are append-only under IRD rules 6(च) and cannot be deleted.');
        });
    }

    /**
     * How many times record() tries before giving up: the first attempt plus
     * one retry after a lost race (unique violation or, outermost, deadlock).
     */
    private const RECORD_ATTEMPTS = 2;

    /**
     * The table has `printed_at` instead of created_at/updated_at, so
     * Eloquent's own timestamp handling has to be switched off entirely.
     */
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'printable_id' => 'integer',
            'copy_number' => 'integer',
            'printed_by' => 'integer',
            'printed_at' => 'datetime',
        ];
    }

    /**
     * Records one print of $document by $user and returns its copy number,
     * where 1 is the original and every number above that prints as
     * "Copy of Original - {n - 1}".
     *
     * Concurrency: the printed document's own row is locked first (when it is
     * a persisted model), so two cashiers printing the same document queue on
     * that one row instead of both reading the same maximum. Locking only the
     * print_logs rows was not enough: a never-printed document has no row,
     * and on MySQL two concurrent `SELECT ... FOR UPDATE` on the same empty
     * range both take gap locks and then deadlock on each other's insert.
     * Lock order is always document row, then print_logs - the order every
     * caller that already locks the document (SaleController::print()) uses.
     *
     * The unique index `print_logs_document_copy_unique` stays the backstop
     * (SQLite has no row locks at all): the loser of a race fails on the
     * constraint rather than silently issuing a second "Original", and is
     * retried once, re-reading the maximum. A deadlock is retried once by
     * Laravel when this is the outermost transaction; inside a caller's
     * transaction MySQL has already rolled the whole thing back, so it is
     * rethrown for the caller, as Laravel does.
     *
     * Safe to call inside a caller's own transaction - Laravel turns the
     * nested call into a savepoint, which is what makes the unique-violation
     * retry valid there too.
     *
     * Also stamps where the print came from, for the IRD audit trail:
     * `ip_address` is the requester's IP (null outside a web request, e.g. a
     * console command) and `method` is inferred from the current route by
     * `methodFromRequest()` - 'pos', 'email' or 'pdf', null with no route.
     * Neither needs a caller argument, so every call site stays unchanged.
     */
    public static function record(Model $document, User $user): int
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(fn (): int => static::appendNext($document, $user), self::RECORD_ATTEMPTS);
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= self::RECORD_ATTEMPTS) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * One attempt of record(): lock the document, read the highest copy
     * number under lock, append the next one.
     */
    private static function appendNext(Model $document, User $user): int
    {
        if ($document->exists) {
            // Global scopes (branch access, soft deletes) are dropped: the lock
            // is only about serialising prints of this exact row.
            $document->newQueryWithoutScopes()
                ->whereKey($document->getKey())
                ->select($document->getQualifiedKeyName())
                ->lockForUpdate()
                ->first();
        }

        $highestCopy = static::query()
            ->where('printable_type', $document->getMorphClass())
            ->where('printable_id', $document->getKey())
            ->lockForUpdate()
            ->max('copy_number');

        $copyNumber = ((int) $highestCopy) + 1;

        static::query()->create([
            'printable_type' => $document->getMorphClass(),
            'printable_id' => $document->getKey(),
            'copy_number' => $copyNumber,
            'printed_by' => $user->getKey(),
            'printed_at' => now(),
            'ip_address' => request()->ip(),
            'method' => static::methodFromRequest(),
        ]);

        return $copyNumber;
    }

    /**
     * How this print was produced, read off the current request's route:
     * 'pos' when the route name or path has a `pos` segment (the till),
     * 'email' when either contains "mail", otherwise 'pdf' (every ordinary
     * print action streams a PDF). Null when there is no routed request, so a
     * console run never claims a method it did not use.
     *
     * `pos` is matched as a whole segment rather than a substring so that an
     * unrelated route such as "deposits" or "purposes" is not logged as a
     * till print.
     *
     * The POS checkout prints through the ordinary GET /sales/{sale}/print
     * route, so it says so explicitly with `?via=pos` (usePosCheckout.js).
     * Only that exact value is honoured. The label is informational: it does
     * not gate anything, so a hand-edited query string can at most mislabel
     * the method of a print that was really made.
     */
    private static function methodFromRequest(): ?string
    {
        $request = request();
        $route = $request->route();

        if ($route === null) {
            return null;
        }

        if ($request->query('via') === 'pos') {
            return 'pos';
        }

        $haystack = strtolower(($route->getName() ?? '').' '.$request->path());

        if (preg_match('/(?:^|[\s.\/_-])pos(?:$|[\s.\/_-])/', $haystack) === 1) {
            return 'pos';
        }

        return str_contains($haystack, 'mail') ? 'email' : 'pdf';
    }

    /**
     * How many times $document has been printed so far. Used by screens that
     * want to warn before a reprint; `record()` does not depend on it.
     */
    public static function copiesPrinted(Model $document): int
    {
        return (int) static::query()
            ->where('printable_type', $document->getMorphClass())
            ->where('printable_id', $document->getKey())
            ->max('copy_number');
    }

    /**
     * The document that was printed.
     *
     * @return MorphTo<Model, $this>
     */
    public function printable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The user who asked for the print. Null once that user is deleted.
     *
     * @return BelongsTo<User, $this>
     */
    public function printedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }
}
