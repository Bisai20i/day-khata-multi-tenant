<?php

namespace App\Support\Reports;

use App\Http\Controllers\Concerns\AllocatesDocumentDiscount;
use App\Models\Customer;
use App\Models\JournalVoucher;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\Supplier;
use App\Support\Branches\BranchFilter;
use App\Support\Money\Money;
use App\Support\Money\Quantity;
use Brick\Math\BigDecimal;
use Generator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The Sales Ledger and Purchase Ledger: every posted bill of a period with
 * all of its item lines. The one builder behind the screen, the Excel / CSV
 * files and the PDF, so they can never disagree.
 *
 * Scope is the Sales / Purchase Register's own (trading documents only, no
 * capital sale or purchase), minus the cancelled bills the register lists
 * but never totals. Returns are left out on purpose. The document totals
 * therefore equal the register's posted totals for the same filters.
 *
 * Line money. `line_total` is stored before VAT and after the line's own
 * discount only. A purchase line also stores its value after its share of
 * the bill discount (`net_value`) and its VAT share; a sale line does not, so
 * a sale's stored amounts are split over ALL its lines (splitDocument(), the
 * item-wise report's own split). From there, for both:
 * - discount = round(quantity x rate) - net: line discount + bill discount share;
 * - total    = net + VAT.
 * Round Off belongs to the bill, not to a line, so a bill's line totals plus
 * its round off equal its stored total. TDS never enters: `total` is the
 * bill's value before any TDS withheld from the settlement.
 *
 * Totals cover the whole filtered set whatever page is shown. Documents are
 * read a chunk at a time, so only their ids are ever all in memory.
 */
class BillItemLedger
{
    use AllocatesDocumentDiscount;

    public const SALES = 'sales-ledger';

    public const PURCHASE = 'purchase-ledger';

    /** Whole documents read at a time. */
    private const DOCUMENT_CHUNK = 500;

    /** Documents summed per query; no models are loaded, so it can be larger. */
    private const TOTALS_CHUNK = 5000;

    /**
     * Ids of every bill in the filtered set, in display order.
     *
     * @var list<int>|null
     */
    private ?array $documentIds = null;

    /**
     * @param  int|null  $storeId  Already passed through BranchFilter::allowedStoreId().
     */
    public function __construct(
        private readonly string $ledger,
        private readonly string $from,
        private readonly string $to,
        private readonly ?int $partyId,
        private readonly ?int $storeId,
        private readonly ?string $paymentMode,
        private readonly BranchFilter $branchFilter,
    ) {
        if (! in_array($ledger, [self::SALES, self::PURCHASE], true)) {
            throw new InvalidArgumentException("Unknown bill ledger [{$ledger}].");
        }
    }

    /**
     * The party model of a ledger: customers buy, suppliers sell.
     *
     * @return class-string<Customer>|class-string<Supplier>
     */
    public static function partyModel(string $ledger): string
    {
        return $ledger === self::PURCHASE ? Supplier::class : Customer::class;
    }

    /**
     * One page of bills. Paged by bill, so a bill's lines are never split
     * over two pages; `sn` keeps counting from the previous page. A page past
     * the end (bills cancelled meanwhile) gives the last page, not an empty one.
     */
    public function paginate(int $perPage): LengthAwarePaginator
    {
        $query = $this->documents()->with($this->displayRelations());
        $page = $query->clone()->paginate($perPage);

        if ($page->currentPage() > $page->lastPage()) {
            $page = $query->clone()->paginate($perPage, page: $page->lastPage());
        }

        $page->withQueryString();

        return $page->setCollection(
            collect($this->rows($page->getCollection(), $page->firstItem() ?? 1))
        );
    }

    /**
     * Totals of the whole filtered set, from the stored bill amounts: every
     * bill's lines are split so they sum back to those amounts exactly, so
     * nothing has to be split again just to be added up. Added up in SQL as
     * scaled integers, since SQLite gives a DECIMAL column REAL affinity.
     *
     * The gross (for the discount) is quantity x rate rounded per line, so
     * equal lines are counted in SQL and multiplied here, exactly.
     *
     * @return array{count: int, vat_amount: string, discount_amount: string, items_total: string, round_off: string, total: string}
     */
    public function totals(): array
    {
        $vat = $net = $gross = $roundOff = $total = Money::zero();
        $cast = DB::connection()->getDriverName() === 'sqlite' ? 'INTEGER' : 'SIGNED';
        $sum = fn (string $column): string => "COALESCE(SUM(CAST(ROUND({$column} * 100) AS {$cast})), 0) as {$column}_scaled";
        $money = fn (mixed $scaled): Money => Money::of((string) BigDecimal::ofUnscaledValue((string) $scaled, 2));

        foreach (array_chunk($this->documentIds(), self::TOTALS_CHUNK) as $ids) {
            $sums = $this->documentQuery()->whereIntegerInRaw('id', $ids)->toBase()
                ->selectRaw(implode(', ', array_map($sum, ['taxable_amount', 'nontaxable_amount', 'vat_amount', 'round_off', 'total'])))
                ->first();

            $net = $net->plus($money($sums->taxable_amount_scaled))->plus($money($sums->nontaxable_amount_scaled));
            $vat = $vat->plus($money($sums->vat_amount_scaled));
            $roundOff = $roundOff->plus($money($sums->round_off_scaled));
            $total = $total->plus($money($sums->total_scaled));

            $lines = $this->isPurchase()
                ? PurchaseLine::query()->whereIntegerInRaw('purchase_id', $ids)
                : SaleLine::query()->whereIntegerInRaw('sale_id', $ids);

            $lines->select('quantity', 'rate')->selectRaw('COUNT(*) as line_count')->groupBy('quantity', 'rate')
                ->get()
                ->each(function (SaleLine|PurchaseLine $line) use (&$gross): void {
                    $gross = $gross->plus($this->grossAmount($line)->toBigDecimal()->multipliedBy((int) $line->line_count));
                });
        }

        return [
            'count' => count($this->documentIds()),
            'vat_amount' => $vat->toString(),
            'discount_amount' => $gross->minus($net)->toString(),
            'items_total' => $net->plus($vat)->toString(),
            'round_off' => $roundOff->toString(),
            'total' => $total->toString(),
        ];
    }

    /**
     * Every bill of the filtered set, a chunk of documents in memory at a time.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function bills(): Generator
    {
        $sn = 1;

        foreach ($this->documentChunks($this->displayRelations()) as $documents) {
            foreach ($this->rows($documents, $sn) as $bill) {
                yield $sn++ => $bill;
            }
        }
    }

    /**
     * The first bills whose item lines fit in $lineCap, whole bills only and
     * always at least one, for the PDF. Stops reading at the cap.
     *
     * @return list<array<string, mixed>>
     */
    public function billsWithinLineCap(int $lineCap): array
    {
        $bills = [];
        $lineCount = 0;

        foreach ($this->bills() as $bill) {
            // A bill without lines still prints one row.
            $lineCount += max(1, count($bill['lines']));

            if ($bills !== [] && $lineCount > $lineCap) {
                break;
            }

            $bills[] = $bill;
        }

        return $bills;
    }

    /**
     * The posted bills in scope, oldest first: the one place the filters live.
     *
     * @return Builder<Sale>|Builder<Purchase>
     */
    private function documents(): Builder
    {
        $table = $this->isPurchase() ? 'purchases' : 'sales';
        $partyColumn = $this->isPurchase() ? 'supplier_id' : 'customer_id';

        return $this->documentQuery()
            ->where('status', 'posted')
            ->whereDate('date', '>=', $this->from)
            ->whereDate('date', '<=', $this->to)
            ->tap(fn (Builder $query) => $this->branchFilter->applyToDocuments($query, "{$table}.branch_id"))
            ->when($this->partyId, fn (Builder $query) => $query->where($partyColumn, $this->partyId))
            ->when($this->storeId, fn (Builder $query) => $query->where('store_id', $this->storeId))
            ->when($this->paymentMode, fn (Builder $query) => $query->where('payment_mode', $this->paymentMode))
            ->orderBy('date')
            ->orderBy('id');
    }

    /**
     * @return Builder<Sale>|Builder<Purchase>
     */
    private function documentQuery(): Builder
    {
        return $this->isPurchase() ? Purchase::query() : Sale::query();
    }

    /**
     * @return list<int>
     */
    private function documentIds(): array
    {
        return $this->documentIds ??= $this->documents()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * Read by id, not by offset: a bill posted meanwhile can neither shift a
     * chunk nor make the listed bills differ from the totalled ones.
     *
     * @param  array<int|string, mixed>  $relations
     * @return Generator<int, EloquentCollection<int, Sale>|EloquentCollection<int, Purchase>>
     */
    private function documentChunks(array $relations): Generator
    {
        foreach (array_chunk($this->documentIds(), self::DOCUMENT_CHUNK) as $ids) {
            yield $this->documentQuery()
                ->whereKey($ids)
                ->with($relations)
                ->orderBy('date')
                ->orderBy('id')
                ->get();
        }
    }

    /**
     * @return array<int|string, mixed>
     */
    private function displayRelations(): array
    {
        return [
            'lines' => fn ($query) => $query->orderBy('id'),
            'lines.item:id,name,unit',
            'lines.itemUnit:id,name',
            ...($this->isPurchase()
                ? ['supplier:id,name', 'journalVoucher:id,voucher_type,voucher_number,series_branch_id']
                : ['customer:id,name']),
        ];
    }

    /**
     * @param  EloquentCollection<int, Sale>|EloquentCollection<int, Purchase>  $documents  With displayRelations() loaded
     * @return list<array<string, mixed>>
     */
    private function rows(EloquentCollection $documents, int $firstSerial): array
    {
        if ($this->isPurchase()) {
            JournalVoucher::loadSeriesBranches($documents->pluck('journalVoucher'));
        }

        $rows = [];

        foreach ($documents as $document) {
            $rows[] = $this->row($document, $firstSerial++);
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Sale|Purchase $document, int $serial): array
    {
        // The stored number, not the current voucher's: an edited purchase is
        // reposted under a voucher from another series but keeps its number.
        $voucherNumber = $document instanceof Purchase
            ? ($document->purchase_number ?? $document->journalVoucher?->displayNumber())
            : null;
        $amounts = $this->lineAmounts($document);

        return [
            'id' => (int) $document->id,
            'sn' => $serial,
            'date' => $document->date->toDateString(),
            'voucher_number' => $voucherNumber === null ? null : (string) $voucherNumber,
            'bill_number' => $document instanceof Purchase ? $document->bill_number : $document->invoice_number,
            'party' => $document instanceof Purchase
                ? $document->supplier?->name
                : ($document->buyer_name ?: $document->customer?->name),
            'payment_mode' => (string) $document->payment_mode,
            'round_off' => Money::of($document->round_off ?? '0')->toString(),
            'total' => Money::of($document->total)->toString(),
            ...$this->branchFilter->rowBranch($document->branch_id),
            'lines' => $document->lines->map(fn (SaleLine|PurchaseLine $line): array => [
                'item' => $line->item?->name,
                'quantity' => Quantity::of($line->quantity)->toString(),
                'bonus_quantity' => Quantity::of($line->bonus_quantity ?? '0')->toString(),
                // The unit the line was entered in: quantity and rate are per that unit.
                'unit' => $line->itemUnit?->name ?? $line->item?->unit,
                'rate' => Quantity::of($line->rate)->toString(),
                'vatable' => (bool) $line->vatable,
                'vat_amount' => $amounts[(int) $line->id]['vat']->toString(),
                'discount_amount' => $amounts[(int) $line->id]['discount']->toString(),
                'total' => $amounts[(int) $line->id]['total']->toString(),
            ])->values()->all(),
        ];
    }

    /**
     * VAT, discount and total of each of a bill's lines, keyed by line id.
     *
     * @return array<int, array{vat: Money, discount: Money, total: Money}>
     */
    private function lineAmounts(Sale|Purchase $document): array
    {
        $components = $document instanceof Purchase
            ? $this->purchaseComponents($document)
            : $this->saleComponents($document);
        $amounts = [];

        foreach ($document->lines as $line) {
            ['net' => $net, 'vat' => $vat] = $components[(int) $line->id];

            $amounts[(int) $line->id] = [
                'vat' => $vat,
                'discount' => $this->grossAmount($line)->minus($net),
                'total' => $net->plus($vat),
            ];
        }

        return $amounts;
    }

    /**
     * @return array<int, array{net: Money, vat: Money}>
     */
    private function saleComponents(Sale $sale): array
    {
        return $this->splitDocument(
            $sale->lines->mapWithKeys(fn (SaleLine $line): array => [
                (int) $line->id => ['line_total' => Money::of($line->line_total), 'vatable' => (bool) $line->vatable],
            ])->sortKeys()->all(),
            Money::of($sale->taxable_amount ?? '0'),
            Money::of($sale->nontaxable_amount ?? '0'),
            Money::of($sale->vat_amount ?? '0'),
            // Round Off stays on the bill here, so there is nothing to split.
            Money::zero(),
        );
    }

    /**
     * Quantity x rate, rounded once, exactly as DocumentCalculator rounded it
     * at posting.
     */
    private function grossAmount(SaleLine|PurchaseLine $line): Money
    {
        return Money::round(
            Quantity::of($line->quantity)->toBigDecimal()->multipliedBy(Quantity::of($line->rate)->toBigDecimal())
        );
    }

    /**
     * @return array<int, array{net: Money, vat: Money}>
     */
    private function purchaseComponents(Purchase $purchase): array
    {
        return $purchase->lines->mapWithKeys(fn (PurchaseLine $line): array => [
            (int) $line->id => [
                'net' => Money::of($line->net_value ?? $line->line_total),
                'vat' => Money::of($line->vat_amount ?? '0'),
            ],
        ])->all();
    }

    private function isPurchase(): bool
    {
        return $this->ledger === self::PURCHASE;
    }
}
