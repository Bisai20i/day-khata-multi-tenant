<?php

namespace App\Models;

use App\Casts\Decimal;
use App\Models\Concerns\GuardsAgainstDeletion;
use App\Models\Concerns\HasLedgerAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A sales agent who may be assigned to a Sale for commission tracking (see
 * Sale::post()). Master-data model like Customer/Supplier - gets its own
 * ledger account via HasLedgerAccount, filed under the "Sales Agents"
 * subgroup (ChartOfAccountsSeeder), credited whenever a sale posts a
 * commission owed to this agent.
 *
 * commission_rate is a UI convenience only (a default % this agent
 * normally earns, used to pre-fill Sales/Create.vue's commission field) -
 * it is never enforced or read by Sale::post() itself.
 */
#[Fillable(['account_id', 'name', 'mobile_no', 'address', 'commission_rate', 'is_active'])]
class Agent extends Model
{
    use GuardsAgainstDeletion, HasFactory, HasLedgerAccount;

    /**
     * The reason this agent cannot be deleted, or null when it is unused.
     *
     * `sales.agent_id` is nullOnDelete, so deleting an agent would silently
     * strip them from posted invoices (IRD 6(kha)/6(ta)). Sales are read
     * without global scopes so other branches' invoices count too. The agent's
     * ledger account is checked for postings directly (commission credits and
     * settlements) rather than through Account::deletionBlocker(), which
     * would always refuse because this very agent references the account.
     */
    public function deletionBlocker(): ?string
    {
        if (! $this->exists) {
            return null;
        }

        if (Sale::query()->withoutGlobalScopes()->where('agent_id', $this->getKey())->exists()) {
            return 'This agent is used on one or more sales and cannot be deleted. Mark the agent inactive instead.';
        }

        if ($this->account_id !== null) {
            $account = Account::query()->withoutGlobalScopes()->find($this->account_id);

            if ($account !== null && $account->hasAnyLedgerLine()) {
                return 'This agent\'s ledger account has entries (commission or settlements) and the agent cannot be deleted. Mark the agent inactive instead.';
            }
        }

        return null;
    }

    public function isDeletionForbidden(): bool
    {
        return $this->deletionBlocker() !== null;
    }

    public function deletionForbiddenMessage(): string
    {
        return $this->deletionBlocker() ?? 'This agent cannot be deleted.';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'commission_rate' => Decimal::class.':2',
            'is_active' => 'boolean',
        ];
    }

    protected function ledgerAccountSubgroupName(): string
    {
        return 'Sales Agents';
    }
}
