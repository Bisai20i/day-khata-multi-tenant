<?php

namespace App\Http\Controllers\Tenant\Assets;

use App\Enums\DepreciationPool;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\Supplier;
use App\Support\Branches\BranchAccounts;
use App\Support\Branches\BranchContext;
use App\Support\Branches\BranchFormOptions;
use App\Support\Branches\BranchListFilter;
use App\Support\Money\Money;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Every amount in and out of this controller is a decimal STRING, validated
 * with `decimal:0,2` so a rate or a cost can never arrive with more decimals
 * than the column stores, and handed to FixedAsset as-is - no float ever
 * touches an asset cost (CONTRACTS C1/C2).
 *
 * Both exception types the fiscal-year guard can raise are caught on every
 * posting action: ClosedFiscalYearGuard::assertDateInOpenYear() throws
 * InvalidArgumentException for a date in no year or a closed one, and
 * AuthorizationException for a non-admin aiming at a reopened year.
 */
class FixedAssetController extends Controller
{
    /**
     * Branches (plan 12, BR12): the register follows the top-bar switcher
     * and names each asset's branch only when several branches can appear;
     * the create form offers a branch picker (the asset's branch, where its
     * purchase, depreciation and disposal post, BR09). Not multi-branch:
     * same query and payload as before.
     */
    public function index(Request $request): Response
    {
        return Inertia::render('Tenant/Assets/FixedAssets/Index', [
            'fixedAssets' => BranchListFilter::apply(FixedAsset::query(), $request)
                ->with(['account:id,code,name', 'journalVoucher:id,voucher_number'])
                ->when(BranchListFilter::columnVisible($request), fn ($query) => $query->with('branch:id,name,code'))
                ->orderByDesc('purchase_date')
                ->orderByDesc('id')
                ->get(),
            // No is_bank flag exists anywhere on Account (see mem.md's Bank
            // Book report finding) - same plain full-account-list picker
            // Purchases/Sales already use for their own bank_account_id field,
            // less the inter-branch control accounts only the system posts
            // (BranchAccounts).
            'accounts' => BranchAccounts::exclude(Account::query())->orderBy('name')->get(['id', 'code', 'name']),
            'suppliers' => Supplier::query()->withCombinedFlag(['id', 'name'])->orderBy('name')->get(),
            'pools' => collect(DepreciationPool::cases())->map(fn (DepreciationPool $pool) => [
                'value' => $pool->value,
                'label' => $pool->value,
                'defaultRate' => $pool->defaultRate(),
            ]),
            ...BranchFormOptions::props($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'asset_name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'in:'.implode(',', array_column(DepreciationPool::cases(), 'value'))],
            'purchase_date' => ['required', 'date'],
            'cost' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999999'],
            'vat_rate' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'salvage_value' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999'],
            'depreciation_method' => ['required', 'in:slm,wdv'],
            'depreciation_rate' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'payment_mode' => ['required', 'in:cash,bank,credit'],
            'bank_account_id' => ['nullable', 'required_if:payment_mode,bank', 'exists:accounts,id', BranchAccounts::notControlAccountRule()],
            'supplier_id' => ['nullable', 'required_if:payment_mode,credit', 'exists:suppliers,id'],
            'narration' => ['nullable', 'string', 'max:255'],
            // The asset's branch (plan 12, BR09); FixedAsset::post() checks it
            // against the actor and defaults it to the posting branch.
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ], [
            'category.in' => 'Please choose a depreciation pool (Pool A to Pool E).',
            'cost.decimal' => 'The cost may have at most 2 decimal places.',
            'vat_rate.decimal' => 'The VAT rate may have at most 2 decimal places.',
            'salvage_value.decimal' => 'The salvage value may have at most 2 decimal places.',
            'depreciation_rate.decimal' => 'The depreciation rate may have at most 2 decimal places.',
        ]);

        try {
            FixedAsset::post($data, $request->user());
        } catch (InvalidArgumentException|AuthorizationException $e) {
            // A refused branch belongs on the branch picker (plan 12, BR12).
            return back()->withErrors([BranchFormOptions::errorField($e, 'cost') => $e->getMessage()])->withInput();
        }

        return redirect()->route('tenant.fixed-assets.index')->with('status', 'Fixed asset added.');
    }

    /**
     * Registers an asset the business already held before this system went
     * live, with no cash/bank movement (T14): posted against Accumulated
     * Depreciation and the opening-balance equity account instead. See
     * FixedAsset::registerExisting()'s docblock for the accounting.
     */
    public function storeExisting(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'asset_name' => ['required', 'string', 'max:255'],
            'category' => ['required', 'in:'.implode(',', array_column(DepreciationPool::cases(), 'value'))],
            'purchase_date' => ['required', 'date'],
            'cost' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:9999999999999'],
            'accumulated_depreciation' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999'],
            'salvage_value' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999'],
            'depreciation_method' => ['required', 'in:slm,wdv'],
            'depreciation_rate' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100'],
            'narration' => ['nullable', 'string', 'max:255'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ], [
            'category.in' => 'Please choose a depreciation pool (Pool A to Pool E).',
            'cost.decimal' => 'The cost may have at most 2 decimal places.',
            'accumulated_depreciation.decimal' => 'The accumulated depreciation may have at most 2 decimal places.',
            'salvage_value.decimal' => 'The salvage value may have at most 2 decimal places.',
            'depreciation_rate.decimal' => 'The depreciation rate may have at most 2 decimal places.',
        ]);

        try {
            FixedAsset::registerExisting($data, $request->user());
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return back()->withErrors([BranchFormOptions::errorField($e, 'cost') => $e->getMessage()])->withInput();
        }

        return redirect()->route('tenant.fixed-assets.index')->with('status', 'Existing asset registered.');
    }

    public function dispose(Request $request, FixedAsset $fixedAsset): RedirectResponse
    {
        $data = $request->validate([
            'disposal_date' => ['required', 'date'],
            'disposal_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999'],
            'disposal_mode' => ['required', 'in:cash,bank'],
            'bank_account_id' => ['nullable', 'required_if:disposal_mode,bank', 'exists:accounts,id', BranchAccounts::notControlAccountRule()],
        ], [
            'disposal_amount.decimal' => 'The disposal amount may have at most 2 decimal places.',
        ]);

        try {
            $fixedAsset->dispose(
                $request->user(),
                $data['disposal_date'],
                $data['disposal_amount'] ?? null,
                $data['disposal_mode'],
                $data['bank_account_id'] ?? null,
            );
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return back()->withErrors(['disposal_amount' => $e->getMessage()]);
        }

        return redirect()->route('tenant.fixed-assets.index')->with('status', 'Fixed asset disposed.');
    }

    public function postDepreciation(Request $request): RedirectResponse
    {
        try {
            $result = FixedAsset::postDepreciationForFiscalYear(FiscalYear::current(), $request->user());
        } catch (InvalidArgumentException|AuthorizationException $e) {
            return back()->withErrors(['depreciation' => $e->getMessage()]);
        }

        $message = $result['posted'] > 0
            ? "Depreciation posted for {$result['posted']} asset(s), totaling ".Money::of($result['total'])->format().'.'
            : $this->nothingDueMessage();

        return redirect()->route('tenant.fixed-assets.index')->with('status', $message);
    }

    /**
     * A restricted user's run only sees the assets of the branches they may
     * use (FixedAsset's access scope), so "all assets" would overstate what
     * was checked for them. The unrestricted wording is unchanged.
     */
    private function nothingDueMessage(): string
    {
        if (BranchContext::isUnrestricted()) {
            return 'No depreciation was due - all assets are already posted for this fiscal year or fully depreciated.';
        }

        return 'No depreciation was due for the branches you can access - their assets are already posted for this fiscal year or fully depreciated.';
    }
}
