<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IRD 6(kha)/6(Ta), T-N4: a posted document must never silently lose the
 * master data it was issued against. These FKs were `nullOnDelete`, so
 * deleting an item unit, unlinked-return item, agent, customer or supplier
 * blanked the reference on already-issued invoices, credit/debit notes and
 * stock adjustments. Switch them to `restrictOnDelete`; app-level
 * `deleting` guards give the friendly message, the database is the backstop.
 *
 * Deliberately NOT touched: document -> own child line cascades, the
 * items -> item_units cascade (guarded in the app), account/project/
 * fiscal-year/journal-voucher/user references (accounts and projects are
 * already guarded by their own deletion blockers; user references are audit
 * columns), and configuration defaults (users.store_id, *.default_store_id).
 *
 * Idempotent: each FK is changed only while it still has its original
 * on-delete action, and skipped if the table, column or FK is absent.
 */
return new class extends Migration
{
    /**
     * Frozen list of [table, column, referenced table, original on-delete action].
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private const FOREIGN_KEYS = [
        ['sale_lines', 'item_unit_id', 'item_units', 'set null'],
        ['purchase_lines', 'item_unit_id', 'item_units', 'set null'],
        ['sale_return_lines', 'item_id', 'items', 'set null'],
        ['sale_return_lines', 'item_unit_id', 'item_units', 'set null'],
        ['purchase_return_lines', 'item_id', 'items', 'set null'],
        ['purchase_return_lines', 'item_unit_id', 'item_units', 'set null'],
        ['stock_adjustment_lines', 'item_unit_id', 'item_units', 'set null'],
        ['sales', 'agent_id', 'agents', 'set null'],
        ['sales_returns', 'customer_id', 'customers', 'set null'],
        ['purchase_returns', 'supplier_id', 'suppliers', 'set null'],
    ];

    public function up(): void
    {
        foreach (self::FOREIGN_KEYS as [$table, $column, $referencedTable, $originalAction]) {
            $foreignKey = $this->findForeignKey($table, $column, $referencedTable);

            if ($foreignKey === null || $foreignKey['on_delete'] !== $originalAction) {
                continue;
            }

            $this->replaceForeignKey($table, $column, $referencedTable, $foreignKey['name'], 'restrict');
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::FOREIGN_KEYS) as [$table, $column, $referencedTable, $originalAction]) {
            $foreignKey = $this->findForeignKey($table, $column, $referencedTable);

            if ($foreignKey === null || $foreignKey['on_delete'] !== 'restrict') {
                continue;
            }

            $this->replaceForeignKey($table, $column, $referencedTable, $foreignKey['name'], $originalAction);
        }
    }

    /**
     * The single-column FK on `$table.$column` pointing at `$referencedTable.id`,
     * or null when the table, column or constraint does not exist.
     *
     * @return array{name: ?string, on_delete: string}|null
     */
    private function findForeignKey(string $table, string $column, string $referencedTable): ?array
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column) || ! Schema::hasTable($referencedTable)) {
            return null;
        }

        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if ($foreignKey['columns'] === [$column]
                && $foreignKey['foreign_table'] === $referencedTable
                && $foreignKey['foreign_columns'] === ['id']) {
                return [
                    'name' => $foreignKey['name'] ?? null,
                    'on_delete' => strtolower((string) $foreignKey['on_delete']),
                ];
            }
        }

        return null;
    }

    /**
     * Drop the FK and re-add it on the same column/reference with a new
     * on-delete action. The column itself (and its nullability) is untouched.
     * SQLite has no constraint names, so it drops by column; MySQL drops by
     * the real constraint name in case it differs from Laravel's default.
     */
    private function replaceForeignKey(string $table, string $column, string $referencedTable, ?string $currentName, string $onDelete): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($column, $referencedTable, $currentName, $onDelete) {
            $blueprint->dropForeign($currentName ?? [$column]);

            $foreign = $blueprint->foreign($column)->references('id')->on($referencedTable);

            match ($onDelete) {
                'restrict' => $foreign->restrictOnDelete(),
                'cascade' => $foreign->cascadeOnDelete(),
                'set null' => $foreign->nullOnDelete(),
            };
        });
    }
};
