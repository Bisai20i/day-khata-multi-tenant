<?php

namespace App\Http\Requests\Tenant\Parties;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Merges one customer and one supplier into a single combined party. The route
 * carries the `can:customers.edit` and `can:suppliers.edit` gates, so authorize()
 * has nothing further to check.
 */
class MergePartyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'keep' => ['required', 'in:customer,supplier'],
            // The merge relabels ledger lines and cannot be undone, so the
            // caller must explicitly acknowledge it.
            'confirm' => ['required', 'accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirm.accepted' => 'Please confirm that you understand this merge cannot be undone.',
        ];
    }
}
