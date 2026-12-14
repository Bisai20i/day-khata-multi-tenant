<?php

namespace App\Http\Controllers\Tenant\Parties;

use App\Exports\Samples\CustomerSampleExport;
use App\Http\Controllers\Concerns\HandlesPartyAreas;
use App\Http\Controllers\Concerns\ImportsCsv;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Customer;
use App\Support\Parties\CombinedParty;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use LogicException;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerController extends Controller
{
    use HandlesPartyAreas, ImportsCsv;

    /** Attempts for the edit transaction: an edit racing another edit of the same combined party may deadlock once. */
    private const UPDATE_ATTEMPTS = 3;

    private const COMBINED_DELETE_MESSAGE = 'This party is both a customer and a supplier with one shared ledger and cannot be deleted from one side.';

    /**
     * Columns of the bulk-import template, in the order they're written to
     * the downloadable CSV. Also doubles as the set of fields read back out
     * of an uploaded file's header row (see ImportsCsv::parseCsvRows).
     *
     * @var list<string>
     */
    private const IMPORT_COLUMNS = ['name', 'address', 'mobile_no', 'email', 'tpin', 'citizenship', 'area'];

    public function index(): Response
    {
        return Inertia::render('Tenant/Parties/Customers/Index', [
            'customers' => Customer::query()->with(['account:id,code,is_combined_party', 'area:id,name'])->latest()->get(),
            'areas' => Area::options(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validated($request);
        $data = $this->withoutBothFields($validated);

        // Field absent or false: exactly the plain customer create.
        if ($this->bothIntent($validated) !== true) {
            Customer::create($data);

            return $this->storedRedirect($request, (string) $data['name']);
        }

        $this->assertMayLinkSupplier($request, $data, $this->bothDuplicateConfirmed($validated));

        // One transaction: a failed link (e.g. a supplier mobile clash) must not leave a plain customer behind.
        DB::transaction(function () use ($data): void {
            CombinedParty::linkSibling(Customer::create($data));
        });

        return $this->storedRedirect($request, (string) $data['name']);
    }

    /**
     * A `quick_add` request comes from the "+ New customer" shortcut on the
     * Sales and POS screens, so it returns there - the open bill keeps its
     * state and the reloaded `customers` prop already holds the new row -
     * instead of landing on the Customers page. The name is in the flash so
     * two quick-adds in a row still each change it (pages toast on change).
     */
    private function storedRedirect(Request $request, string $name): RedirectResponse
    {
        if ($request->boolean('quick_add')) {
            return back()->with('status', "Customer \"{$name}\" added.");
        }

        return redirect()->route('tenant.customers.index')->with('status', 'Customer added.');
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $this->validated($request, $customer);
        $data = $this->withoutBothFields($validated);
        $alsoSupplier = $this->bothIntent($validated);

        if ($alsoSupplier === true && $customer->is_walk_in) {
            throw ValidationException::withMessages([
                'also_supplier' => 'The walk-in customer cannot also be a supplier.',
            ]);
        }

        // An ordinary customer is saved exactly as before (no extra lock held while its account is
        // updated, so an edit can never deadlock against a sale being posted for the same customer).
        if (! CombinedParty::customerIsCombined($customer) && $alsoSupplier !== true) {
            // The walk-in customer is a system default with no real address.
            if ($customer->is_walk_in) {
                unset($data['area_id']);
            }

            $customer->update($data);

            return redirect()->route('tenant.customers.index')->with('status', 'Customer updated.');
        }

        // A combined party: one transaction for the row, its account (HasLedgerAccount `updated`
        // hook) and the mirrored supplier row, so a failure leaves nothing half-saved. The
        // row is re-read under lock so the combined checks see what a concurrent merge left; the
        // callback re-checks everything it uses, which makes a deadlock retry safe.
        $duplicateConfirmed = $this->bothDuplicateConfirmed($validated);

        DB::transaction(function () use ($request, $customer, $data, $alsoSupplier, $duplicateConfirmed): void {
            $locked = Customer::query()->whereKey($customer->getKey())->lockForUpdate()->firstOrFail();
            $isCombined = CombinedParty::customerIsCombined($locked);

            // Turning "also a supplier" on: checked before anything is written.
            if ($alsoSupplier === true && ! $isCombined) {
                $this->assertMayLinkSupplier($request, $data, $duplicateConfirmed, $locked);
            }

            // Turning it off: only the supplier-delete permission may remove the supplier side. The
            // supplier row is removed BEFORE the customer row is saved, so the save is not mirrored
            // onto (or mobile-checked against) a row that is about to disappear, and the shared-field
            // guards below, which protect that row, do not apply.
            if ($alsoSupplier === false && $isCombined) {
                $this->assertMayUnlinkSupplier($request);
                CombinedParty::unlinkSibling($locked, 'also_supplier');
                $isCombined = false;
            } else {
                $this->assertMayEditSharedDetails($request, $locked, $data);
                $this->assertSiblingMobileFree($locked, $data['mobile_no'] ?? null);
            }

            // The walk-in customer is a system default with no real address.
            if ($locked->is_walk_in) {
                unset($data['area_id']);
            }

            $locked->update($data);

            if ($alsoSupplier === true && ! $isCombined) {
                CombinedParty::linkSibling($locked->refresh());
            }
        }, self::UPDATE_ATTEMPTS);

        return redirect()->route('tenant.customers.index')->with('status', 'Customer updated.');
    }

    public function destroy(Customer $customer): RedirectResponse
    {
        if (CombinedParty::customerIsCombined($customer)) {
            return back()->withErrors(['customer' => self::COMBINED_DELETE_MESSAGE]);
        }

        // The walk-in customer is a system default every POS sale and
        // abbreviated invoice can fall back to (audit section 3 "Sales");
        // deleting it would break that default for every future sale.
        if ($customer->is_walk_in) {
            return back()->withErrors(['customer' => 'The walk-in customer cannot be deleted.']);
        }

        // IRD 6(kha)/6(ta): a customer named on any issued or posted document
        // (or with any ledger entry) is never deleted. Re-checked under a row
        // lock so a sale or receipt posted a moment ago cannot slip past.
        try {
            DB::transaction(function () use ($customer): void {
                $locked = Customer::query()->whereKey($customer->getKey())->lockForUpdate()->firstOrFail();

                if ($blocker = $locked->deletionBlocker()) {
                    throw ValidationException::withMessages(['customer' => $blocker]);
                }

                $locked->delete();
            });
        } catch (LogicException $e) {
            return back()->withErrors(['customer' => $e->getMessage()]);
        }

        return redirect()->route('tenant.customers.index')->with('status', 'Customer deleted.');
    }

    /**
     * Downloads a blank CSV template with the exact header this app's import
     * expects, plus one example row.
     */
    public function importSampleExcel()
    {
        return Excel::download(new CustomerSampleExport, 'customer-import-sample.xlsx');
    }

    public function importTemplate(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, self::IMPORT_COLUMNS);
            fputcsv($handle, ['Ram Sharma', 'Kathmandu-10', '9800000001', 'ram@example.com', '123456789', '12-34-56-78901', '']);
            fclose($handle);
        }, 'customer-import-template.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Row-by-row validated bulk import. Rows that fail validation, or repeat
     * a mobile number already seen earlier in the same file, are skipped and
     * reported rather than aborting the whole import. The rows that do pass
     * are created one at a time (not a raw bulk insert) so Customer's
     * HasLedgerAccount model event still fires for each one, and the whole
     * batch is wrapped in a transaction so a failure partway through can't
     * leave a half-imported file.
     */
    public function import(Request $request): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls'],
        ]);

        $rows = $this->parseCsvRows($request->file('file'));

        if ($rows === null || ! array_key_exists('name', $rows[0])) {
            return back()->withErrors(['file' => 'That file could not be read. Make sure it matches the downloaded template and has a "name" column.']);
        }

        $seenMobiles = [];
        $skipped = [];
        $validRows = [];
        $areaIds = Area::idsByLowerName();

        foreach ($rows as $index => $row) {
            $data = [
                'name' => $row['name'] ?? '',
                'address' => $row['address'] ?? '',
                'mobile_no' => $row['mobile_no'] ?? '',
                'email' => $row['email'] ?? '',
                'tpin' => $row['tpin'] ?? '',
                'citizenship' => $row['citizenship'] ?? '',
            ];
            $areaName = Area::normalizeName($row['area'] ?? '');

            $validator = Validator::make($data, [
                'name' => ['required', 'string', 'max:255'],
                'address' => ['nullable', 'string', 'max:255'],
                'mobile_no' => ['nullable', 'string', 'max:20', Rule::unique('customers', 'mobile_no')],
                'email' => ['nullable', 'email', 'max:255'],
                'tpin' => ['nullable', 'string', 'max:50'],
                'citizenship' => ['nullable', 'string', 'max:100'],
            ]);

            $rowNumber = $index + 2; // +1 for the 0-based index, +1 for the header row.

            if ($validator->fails()) {
                $skipped[] = ['row' => $rowNumber, 'name' => $data['name'], 'reason' => $validator->errors()->first()];

                continue;
            }

            // Before the mobile is registered as seen: a row skipped for its area must not
            // make a later, valid row with the same mobile look like a duplicate.
            if ($areaName !== '' && ! isset($areaIds[mb_strtolower($areaName)])) {
                $skipped[] = ['row' => $rowNumber, 'name' => $data['name'], 'reason' => "Unknown area \"{$areaName}\". Create it on the Areas page first."];

                continue;
            }

            $mobileKey = strtolower($data['mobile_no']);

            if ($mobileKey !== '' && isset($seenMobiles[$mobileKey])) {
                $skipped[] = ['row' => $rowNumber, 'name' => $data['name'], 'reason' => 'Duplicate mobile number already used earlier in this file.'];

                continue;
            }

            if ($mobileKey !== '') {
                $seenMobiles[$mobileKey] = true;
            }

            $validRows[] = array_map(static fn (string $value): ?string => $value === '' ? null : $value, $data)
                + ['area_id' => $areaName === '' ? null : $areaIds[mb_strtolower($areaName)]];
        }

        $imported = 0;

        if ($validRows !== []) {
            DB::transaction(function () use ($validRows, &$imported): void {
                foreach ($validRows as $data) {
                    Customer::create($data);
                    $imported++;
                }
            });
        }

        $total = $imported + count($skipped);

        return redirect()->route('tenant.customers.index')
            ->with('status', "Imported {$imported} of {$total} customer(s).")
            ->with('importResult', ['imported' => $imported, 'skipped' => $skipped]);
    }

    /**
     * Sets or clears the area of the selected customers (the walk-in customer is skipped).
     */
    public function assignArea(Request $request): RedirectResponse
    {
        return $this->bulkAssignArea($request, Customer::class, 'tenant.customers.index', 'customer', protectedFlag: 'is_walk_in');
    }

    /**
     * Editing a combined party's shared details (name, mobile, address, email,
     * TPIN) is mirrored onto its supplier row, so it also needs the suppliers.edit
     * permission. Only a shared field that actually changes counts; non-combined
     * customers are never affected.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertMayEditSharedDetails(Request $request, Customer $customer, array $data): void
    {
        if ($request->user()?->can('suppliers.edit') || ! CombinedParty::customerIsCombined($customer)) {
            return;
        }

        $normalise = fn (mixed $value): ?string => ($value = trim((string) $value)) === '' ? null : $value;

        foreach (['name', 'mobile_no', 'address', 'email', 'tpin'] as $field) {
            if (array_key_exists($field, $data) && $normalise($data[$field]) !== $normalise($customer->{$field})) {
                throw ValidationException::withMessages([
                    $field => 'This party is also a supplier; changing its shared details needs the suppliers.edit permission.',
                ]);
            }
        }
    }

    /**
     * A combined party mirrors its mobile number into the supplier row that shares
     * its account, so the suppliers table's uniqueness must hold too. Rejects up-front
     * with a friendly message; non-combined customers are never checked here.
     */
    private function assertSiblingMobileFree(Customer $customer, ?string $mobileNo): void
    {
        if ($mobileNo === null || $mobileNo === '' || ! CombinedParty::customerIsCombined($customer)) {
            return;
        }

        $clash = DB::table('suppliers')
            ->where('mobile_no', $mobileNo)
            ->where('account_id', '!=', $customer->account_id)
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages([
                'mobile_no' => 'This mobile number already belongs to another supplier record.',
            ]);
        }
    }

    /**
     * The "Both customer and supplier" checkbox: null when the field was not sent (no change
     * at all), otherwise the requested state.
     *
     * @param  array<string, mixed>  $validated
     */
    private function bothIntent(array $validated): ?bool
    {
        if (! array_key_exists('also_supplier', $validated) || $validated['also_supplier'] === null) {
            return null;
        }

        $wanted = filter_var($validated['also_supplier'], FILTER_VALIDATE_BOOLEAN);

        // A form opened on a plain customer always posts `false`. If the customer was linked in the
        // meantime that `false` is stale, not a request to unlink: only unlink when the form saw it combined.
        if ($wanted === false && array_key_exists('was_combined', $validated)
            && ! filter_var($validated['was_combined'], FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        return $wanted;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function bothDuplicateConfirmed(array $validated): bool
    {
        return filter_var($validated['confirm_both_duplicate'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Drops the two form-only flags so they never reach Customer::create()/update().
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function withoutBothFields(array $validated): array
    {
        unset($validated['also_supplier'], $validated['confirm_both_duplicate'], $validated['was_combined']);

        return $validated;
    }

    /**
     * Guards turning a customer into a combined party: not the walk-in customer, needs the
     * suppliers.create permission, and a same-name/TPIN separate supplier asks for confirmation
     * first (reported on `both_duplicate`; the form resubmits with confirm_both_duplicate).
     *
     * @param  array<string, mixed>  $data  The customer's validated details (without the form-only flags).
     */
    private function assertMayLinkSupplier(Request $request, array $data, bool $duplicateConfirmed, ?Customer $existing = null): void
    {
        if ($existing?->is_walk_in) {
            throw ValidationException::withMessages([
                'also_supplier' => 'The walk-in customer cannot also be a supplier.',
            ]);
        }

        if (! $request->user()?->can('suppliers.create')) {
            throw ValidationException::withMessages([
                'also_supplier' => 'You need the suppliers.create permission to also add this party as a supplier.',
            ]);
        }

        if ($duplicateConfirmed) {
            return;
        }

        $warning = CombinedParty::duplicateWarning(
            'customer',
            (string) $data['name'],
            $data['tpin'] ?? null,
            $existing?->account_id,
        );

        if ($warning !== null) {
            throw ValidationException::withMessages(['both_duplicate' => $warning]);
        }
    }

    private function assertMayUnlinkSupplier(Request $request): void
    {
        if (! $request->user()?->can('suppliers.delete')) {
            throw ValidationException::withMessages([
                'also_supplier' => 'You need the suppliers.delete permission to remove the supplier side of this party.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Customer $customer = null): array
    {
        return $request->validate([
            'also_supplier' => ['sometimes', 'nullable', 'boolean'],
            'confirm_both_duplicate' => ['sometimes', 'nullable', 'boolean'],
            'was_combined' => ['sometimes', 'nullable', 'boolean'],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'mobile_no' => ['nullable', 'string', 'max:20', Rule::unique('customers')->ignore($customer)],
            'email' => ['nullable', 'email', 'max:255'],
            'tpin' => ['nullable', 'string', 'max:50'],
            'citizenship' => ['nullable', 'string', 'max:100'],
            'area_id' => ['nullable', 'integer', 'exists:areas,id'],
            'invoicing_mode' => ['nullable', 'string', Rule::in(Customer::INVOICING_MODES)],
        ]);
    }
}
