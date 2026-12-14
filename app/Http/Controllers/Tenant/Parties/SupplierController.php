<?php

namespace App\Http\Controllers\Tenant\Parties;

use App\Exports\Samples\SupplierSampleExport;
use App\Http\Controllers\Concerns\HandlesPartyAreas;
use App\Http\Controllers\Concerns\ImportsCsv;
use App\Http\Controllers\Controller;
use App\Models\Area;
use App\Models\Supplier;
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

class SupplierController extends Controller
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
    private const IMPORT_COLUMNS = ['name', 'address', 'mobile_no', 'email', 'tpin', 'area', 'vat_registered'];

    /**
     * Accepted (lower-cased) values of the optional `vat_registered` import column,
     * mapped to suppliers.is_vat_registered. A blank cell or a file without the
     * column is not listed here: it keeps the column default (VAT registered).
     *
     * @var array<string, bool>
     */
    private const VAT_REGISTERED_VALUES = [
        'yes' => true, 'y' => true, 'true' => true, '1' => true, 'vat' => true,
        'no' => false, 'n' => false, 'false' => false, '0' => false, 'pan' => false,
    ];

    public function index(): Response
    {
        return Inertia::render('Tenant/Parties/Suppliers/Index', [
            'suppliers' => Supplier::query()->with(['account:id,code,is_combined_party', 'area:id,name'])->latest()->get(),
            'areas' => Area::options(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        [$alsoCustomer, $confirmedDuplicate] = $this->takeBothFlags($data);

        if ($alsoCustomer !== true) {
            Supplier::create($data);

            return $this->storedRedirect($request, (string) $data['name']);
        }

        $this->assertMayAddCustomerSide($request);
        $this->assertNoBothDuplicate($data, $confirmedDuplicate, null);

        // The supplier and its customer sibling are created together or not at all.
        DB::transaction(function () use ($data): void {
            CombinedParty::linkSibling(Supplier::create($data));
        });

        return $this->storedRedirect($request, (string) $data['name']);
    }

    /**
     * A `quick_add` request comes from the "+ New supplier" shortcut on the
     * Purchase screen, so it returns there - the open bill keeps its state
     * and the reloaded `suppliers` prop already holds the new row - instead
     * of landing on the Suppliers page. The name is in the flash so two
     * quick-adds in a row still each change it (pages toast on change).
     */
    private function storedRedirect(Request $request, string $name): RedirectResponse
    {
        if ($request->boolean('quick_add')) {
            return back()->with('status', "Supplier \"{$name}\" added.");
        }

        return redirect()->route('tenant.suppliers.index')->with('status', 'Supplier added.');
    }

    public function update(Request $request, Supplier $supplier): RedirectResponse
    {
        $data = $this->validated($request, $supplier);
        [$alsoCustomer, $confirmedDuplicate] = $this->takeBothFlags($data);

        // An ordinary supplier is saved exactly as before (no extra lock held across the account update).
        if ($alsoCustomer !== true && ! CombinedParty::supplierIsCombined($supplier)) {
            $supplier->update($data);

            return redirect()->route('tenant.suppliers.index')->with('status', 'Supplier updated.');
        }

        // A combined party (or one being linked/unlinked): one transaction for the row, its
        // account (HasLedgerAccount `updated` hook) and the customer row, so a failure leaves
        // nothing half-saved. The row is re-read under lock so the combined checks see what a
        // concurrent merge left; the callback re-checks everything it uses, which makes a
        // deadlock retry safe.
        DB::transaction(function () use ($request, $supplier, $data, $alsoCustomer, $confirmedDuplicate): void {
            $locked = Supplier::query()->whereKey($supplier->getKey())->lockForUpdate()->firstOrFail();

            $isCombined = CombinedParty::supplierIsCombined($locked);
            $linking = $alsoCustomer === true && ! $isCombined;
            $unlinking = $alsoCustomer === false && $isCombined;

            if ($linking) {
                $this->assertMayAddCustomerSide($request);
                $this->assertNoBothDuplicate($data, $confirmedDuplicate, $locked->account_id);
            } elseif ($unlinking) {
                $this->assertMayRemoveCustomerSide($request);
                // Removed first: the customer row is going away, so there is nothing to mirror onto.
                CombinedParty::unlinkSibling($locked, 'also_customer');
            } elseif ($isCombined) {
                $this->assertMayEditSharedDetails($request, $locked, $data);
                $this->assertSiblingMobileFree($locked, $data['mobile_no'] ?? null);
            }

            $locked->update($data);

            if ($linking) {
                CombinedParty::linkSibling($locked->fresh());
            }
        }, self::UPDATE_ATTEMPTS);

        return redirect()->route('tenant.suppliers.index')->with('status', 'Supplier updated.');
    }

    public function destroy(Supplier $supplier): RedirectResponse
    {
        if (CombinedParty::supplierIsCombined($supplier)) {
            return back()->withErrors(['supplier' => self::COMBINED_DELETE_MESSAGE]);
        }

        try {
            $blocker = DB::transaction(function () use ($supplier): ?string {
                $locked = Supplier::query()->whereKey($supplier->getKey())->lockForUpdate()->firstOrFail();

                if ($blocker = $locked->deletionBlocker()) {
                    return $blocker;
                }

                $locked->delete();

                return null;
            });
        } catch (LogicException $e) {
            // Fallback: the model-level delete guard refused (e.g. a document appeared mid-request).
            return back()->withErrors(['supplier' => $e->getMessage()]);
        }

        if ($blocker !== null) {
            return back()->withErrors(['supplier' => $blocker]);
        }

        return redirect()->route('tenant.suppliers.index')->with('status', 'Supplier deleted.');
    }

    /**
     * Downloads a blank CSV template with the exact header this app's import
     * expects, plus one example row.
     */
    public function importSampleExcel()
    {
        return Excel::download(new SupplierSampleExport, 'supplier-import-sample.xlsx');
    }

    public function importTemplate(): StreamedResponse
    {
        return response()->streamDownload(function (): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, self::IMPORT_COLUMNS);
            fputcsv($handle, ['ABC Traders', 'Kathmandu-10', '9800000001', 'contact@abctraders.com', '123456789', '', 'Yes']);
            fclose($handle);
        }, 'supplier-import-template.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Row-by-row validated bulk import. Rows that fail validation, or repeat
     * a mobile number already seen earlier in the same file, are skipped and
     * reported rather than aborting the whole import. The rows that do pass
     * are created one at a time (not a raw bulk insert) so Supplier's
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
            ];
            $areaName = Area::normalizeName($row['area'] ?? '');

            $validator = Validator::make($data, [
                'name' => ['required', 'string', 'max:255'],
                'address' => ['nullable', 'string', 'max:255'],
                'mobile_no' => ['nullable', 'string', 'max:20', Rule::unique('suppliers', 'mobile_no')],
                'email' => ['nullable', 'email', 'max:255'],
                'tpin' => ['nullable', 'string', 'max:50'],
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

            // Same ordering reason as the area check above. Blank / absent column = keep the default.
            // The header is also accepted as "VAT Registered" / "vat-registered" / "is_vat_registered",
            // and a number-formatted Excel cell ("1.00") reads as its integer.
            $vatRaw = trim((string) ($row['vat_registered'] ?? $row['vat registered'] ?? $row['vat-registered'] ?? $row['is_vat_registered'] ?? ''));
            $vatKey = mb_strtolower(preg_replace('/^([01])\.0+$/', '$1', $vatRaw));

            if ($vatRaw !== '' && ! array_key_exists($vatKey, self::VAT_REGISTERED_VALUES)) {
                $skipped[] = ['row' => $rowNumber, 'name' => $data['name'], 'reason' => "Invalid vat_registered value \"{$vatRaw}\". Use Yes/No (or VAT/PAN), or leave it blank for VAT registered."];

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

            if ($vatRaw !== '') {
                $validRows[array_key_last($validRows)]['is_vat_registered'] = self::VAT_REGISTERED_VALUES[$vatKey];
            }
        }

        $imported = 0;

        if ($validRows !== []) {
            DB::transaction(function () use ($validRows, &$imported): void {
                foreach ($validRows as $data) {
                    Supplier::create($data);
                    $imported++;
                }
            });
        }

        $total = $imported + count($skipped);

        return redirect()->route('tenant.suppliers.index')
            ->with('status', "Imported {$imported} of {$total} supplier(s).")
            ->with('importResult', ['imported' => $imported, 'skipped' => $skipped]);
    }

    /**
     * Sets or clears the area of the selected suppliers.
     */
    public function assignArea(Request $request): RedirectResponse
    {
        return $this->bulkAssignArea($request, Supplier::class, 'tenant.suppliers.index', 'supplier');
    }

    /**
     * Removes the "both customer and supplier" form flags from the validated data
     * (they are never model attributes) and returns them. A flag that is absent or
     * null means "no change": $alsoCustomer is then null.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: ?bool, 1: bool} [also_customer, confirm_both_duplicate]
     */
    private function takeBothFlags(array &$data): array
    {
        $alsoCustomer = isset($data['also_customer']) ? filter_var($data['also_customer'], FILTER_VALIDATE_BOOLEAN) : null;
        $confirmed = isset($data['confirm_both_duplicate']) && filter_var($data['confirm_both_duplicate'], FILTER_VALIDATE_BOOLEAN);

        // A form opened on a plain supplier always posts `false`. If the supplier was linked in the
        // meantime that `false` is stale, not a request to unlink: only unlink when the form saw it combined.
        if ($alsoCustomer === false && isset($data['was_combined'])
            && ! filter_var($data['was_combined'], FILTER_VALIDATE_BOOLEAN)) {
            $alsoCustomer = null;
        }

        unset($data['also_customer'], $data['confirm_both_duplicate'], $data['was_combined']);

        return [$alsoCustomer, $confirmed];
    }

    private function assertMayAddCustomerSide(Request $request): void
    {
        if (! $request->user()?->can('customers.create')) {
            throw ValidationException::withMessages([
                'also_customer' => 'You need the customers.create permission to also add this party as a customer.',
            ]);
        }
    }

    private function assertMayRemoveCustomerSide(Request $request): void
    {
        if (! $request->user()?->can('customers.delete')) {
            throw ValidationException::withMessages([
                'also_customer' => 'You need the customers.delete permission to remove the customer side of this party.',
            ]);
        }
    }

    /**
     * Warns (once) when a separate customer with the same name/TPIN already exists. The
     * form shows the message with a "Link anyway" action that resubmits confirmed.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertNoBothDuplicate(array $data, bool $confirmed, ?int $excludeAccountId): void
    {
        if ($confirmed) {
            return;
        }

        $tpin = isset($data['tpin']) ? (string) $data['tpin'] : null;
        $warning = CombinedParty::duplicateWarning('supplier', (string) ($data['name'] ?? ''), $tpin, $excludeAccountId);

        if ($warning !== null) {
            throw ValidationException::withMessages(['both_duplicate' => $warning]);
        }
    }

    /**
     * Editing a combined party's shared details (name, mobile, address, email,
     * TPIN) is mirrored onto its customer row, so it also needs the customers.edit
     * permission. Only a shared field that actually changes counts; non-combined
     * suppliers are never affected.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertMayEditSharedDetails(Request $request, Supplier $supplier, array $data): void
    {
        if ($request->user()?->can('customers.edit') || ! CombinedParty::supplierIsCombined($supplier)) {
            return;
        }

        $normalise = fn (mixed $value): ?string => ($value = trim((string) $value)) === '' ? null : $value;

        foreach (['name', 'mobile_no', 'address', 'email', 'tpin'] as $field) {
            if (array_key_exists($field, $data) && $normalise($data[$field]) !== $normalise($supplier->{$field})) {
                throw ValidationException::withMessages([
                    $field => 'This party is also a customer; changing its shared details needs the customers.edit permission.',
                ]);
            }
        }
    }

    /**
     * A combined party mirrors its mobile number into the customer row that shares
     * its account, so the customers table's uniqueness must hold too. Rejects up-front
     * with a friendly message; non-combined suppliers are never checked here.
     */
    private function assertSiblingMobileFree(Supplier $supplier, ?string $mobileNo): void
    {
        if ($mobileNo === null || $mobileNo === '' || ! CombinedParty::supplierIsCombined($supplier)) {
            return;
        }

        $clash = DB::table('customers')
            ->where('mobile_no', $mobileNo)
            ->where('account_id', '!=', $supplier->account_id)
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages([
                'mobile_no' => 'This mobile number already belongs to another customer record.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Supplier $supplier = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'mobile_no' => ['nullable', 'string', 'max:20', Rule::unique('suppliers')->ignore($supplier)],
            'email' => ['nullable', 'email', 'max:255'],
            'tpin' => ['nullable', 'string', 'max:50'],
            // PAN / non-VAT purchase mode default (item 2): a supplier who
            // is not VAT registered can only issue a PAN bill, so a purchase
            // against them opens with the toggle already checked.
            'is_vat_registered' => ['boolean'],
            'area_id' => ['nullable', 'integer', 'exists:areas,id'],
            // Optional "both customer and supplier" controls; stripped by takeBothFlags().
            'also_customer' => ['sometimes', 'nullable', 'boolean'],
            'confirm_both_duplicate' => ['sometimes', 'nullable', 'boolean'],
            'was_combined' => ['sometimes', 'nullable', 'boolean'],
        ]);
    }
}
