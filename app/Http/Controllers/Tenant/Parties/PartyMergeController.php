<?php

namespace App\Http\Controllers\Tenant\Parties;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Parties\MergePartyRequest;
use App\Models\Customer;
use App\Models\Supplier;
use App\Support\Money\Money;
use App\Support\Parties\CombinedParty;
use App\Support\Parties\PartyMerge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Merge a customer and a supplier into one combined party (one shared ledger
 * account). The routes carry both `can:customers.edit` and `can:suppliers.edit`.
 */
class PartyMergeController extends Controller
{
    private const CANDIDATE_LIMIT = 15;

    /**
     * Typeahead for the merge modal: parties of one type matching the query by
     * name or mobile number. Already-combined parties are returned but flagged.
     */
    public function candidates(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:customer,supplier'],
            'q' => ['required', 'string', 'min:2', 'max:100'],
        ]);

        // '!' as the LIKE escape character: MySQL and SQLite both accept a one-character
        // ESCAPE clause, but SQLite has no default escape (and '\\' differs between the two).
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($validated['q'])).'%';

        $query = $validated['type'] === 'customer'
            ? Customer::query()->where('is_walk_in', false)
            : Supplier::query();

        $parties = $query
            ->where(fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("mobile_no LIKE ? ESCAPE '!'", [$pattern]))
            ->orderBy('name')
            ->limit(self::CANDIDATE_LIMIT)
            ->get(['id', 'account_id', 'name', 'mobile_no', 'address']);

        // One lookup for every row, rather than a query per candidate.
        $combined = array_flip(CombinedParty::combinedAccountIds());

        return response()->json([
            'data' => $parties->map(fn ($party): array => [
                'id' => $party->id,
                'name' => $party->name,
                'mobile_no' => $party->mobile_no,
                'address' => $party->address,
                'is_combined' => $party->account_id !== null && isset($combined[(int) $party->account_id]),
            ])->values()->all(),
        ]);
    }

    /**
     * Read-only summary of what a merge would do (blockers, warnings, balances).
     * Besides `blockers` (problems that apply whichever record is kept), the JSON
     * carries `blockers_by_keep` => {customer: string[], supplier: string[]}, the
     * blockers for each keep choice; a choice with an empty list can be merged.
     */
    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_id' => ['required', 'integer', 'min:1'],
            'supplier_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json(
            ['status' => true] + PartyMerge::preview((int) $validated['customer_id'], (int) $validated['supplier_id'])
        );
    }

    /**
     * A blocked merge surfaces as a validation error under the `merge` key
     * (thrown by PartyMerge::merge()), which Inertia hands back as form errors.
     */
    public function store(MergePartyRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $result = PartyMerge::merge(
            (int) $validated['customer_id'],
            (int) $validated['supplier_id'],
            $validated['keep'],
        );

        $amount = Money::of($result['net'])->abs()->format();
        $outstanding = $result['side'] === CombinedParty::SETTLED
            ? 'Combined balance: settled.'
            : 'Combined outstanding: '.$amount.' '.ucfirst((string) $result['side']).'.';

        return redirect()->back()->with(
            'status',
            "{$result['name']} is now both a Customer and a Supplier with one ledger. {$outstanding}"
        );
    }
}
