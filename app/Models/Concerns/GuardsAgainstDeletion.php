<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Refuses to hard-delete a model row once it has become a legal record
 * (IRD e-billing rule 6(kha)/6(ta): an issued invoice, its lines, and the
 * credit notes against it must never be removed - they are cancelled, never
 * deleted).
 *
 * The using model implements isDeletionForbidden(); when it returns true
 * the `deleting` listener throws a LogicException and the row stays. The
 * message can be tailored by overriding deletionForbiddenMessage().
 *
 * Limits, on purpose:
 * - Model events only fire for per-model deletes ($model->delete(),
 *   Model::destroy(), a relation's ->each->delete()). A query-builder mass
 *   delete (`Model::query()->...->delete()`, `$model->lines()->delete()`)
 *   and a database-level ON DELETE CASCADE never reach this guard. Code that
 *   must never delete issued rows must not use those either.
 * - deleteQuietly() and Model::withoutEvents() also skip it.
 *
 * Used by Sale, SaleLine, SalesReturn, SaleReturnLine and the master records
 * that issued documents reference (Item, ItemUnit, Customer, Supplier, Agent,
 * Store, Brand, ItemCategory, ItemSubcategory, ItemVariety).
 */
trait GuardsAgainstDeletion
{
    /**
     * Whether this row is a record that must never be hard-deleted.
     * Implementations should read persisted state (getRawOriginal()), not
     * unsaved in-memory edits, so that changing an attribute in memory
     * cannot unlock a delete.
     */
    abstract public function isDeletionForbidden(): bool;

    protected static function bootGuardsAgainstDeletion(): void
    {
        static::deleting(function (Model $model): void {
            /** @var Model&self $model */
            if ($model->isDeletionForbidden()) {
                throw new LogicException($model->deletionForbiddenMessage());
            }
        });
    }

    /**
     * The exception message shown when a delete is refused.
     */
    public function deletionForbiddenMessage(): string
    {
        return class_basename($this).' #'.$this->getKey().' is an issued record and can never be deleted. Cancel it instead.';
    }
}
