<?php

namespace App\Observers;

use App\Models\ActivityLog;
use App\Models\Agent;
use App\Models\Branch;
use App\Models\Brand;
use App\Models\Customer;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemUnit;
use App\Models\Project;
use App\Models\Store;
use App\Models\Supplier;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Stringable;
use UnitEnum;

/**
 * A single generic observer, attached to a fixed list of financial models in
 * AppServiceProvider::boot() - deliberately never touches any of those
 * models' own files (see AppServiceProvider's docblock for why).
 *
 * What each action stores (IRD Phase 2, T-L1):
 * - created: `changes` = the full attribute snapshot, `old_values` null.
 * - updated: `changes` = the new values of exactly the changed keys,
 *   `old_values` = the before-image of those same keys.
 * - deleted: `changes` null, `old_values` = the full attribute snapshot.
 *
 * Every value is the raw stored attribute (never a cast object, never a
 * float computed here - money rule C1-C3), with hidden attributes and the
 * per-model EXTRA_REDACTED keys replaced by REDACTED. Full snapshots leave
 * out created_at/updated_at (the log row has its own timestamp).
 */
class ActivityLogObserver
{
    /**
     * Stored in place of a hidden attribute's value in a logged change set.
     */
    public const REDACTED = '[redacted]';

    /**
     * Longest string value copied into a snapshot, so one huge text column
     * cannot blow up the log row.
     */
    private const MAX_STRING_LENGTH = 2000;

    /**
     * Models whose log description also carries their `name` attribute.
     * Deliberately limited to the master records whose creation is logged
     * by AppServiceProvider's created-only hooks, so every other model's
     * description stays exactly "Class #id action".
     *
     * @var list<class-string<Model>>
     */
    private const NAMED_MODELS = [
        Item::class, Customer::class, Supplier::class, Brand::class, Branch::class,
        Store::class, Agent::class, Project::class, ItemCategory::class, ItemUnit::class,
    ];

    /**
     * Attributes redacted on top of a model's own $hidden. Item's
     * purchase_rate must never reach the log: Item is not branch-scoped, so
     * BranchMorphVisibility would show another branch's purchase rate (see
     * the created-only hook comment in AppServiceProvider::boot()). Add a
     * model here, keyed by class, to redact more of its keys.
     *
     * @var array<class-string<Model>, list<string>>
     */
    private const EXTRA_REDACTED = [
        Item::class => ['purchase_rate'],
        ItemUnit::class => ['purchase_rate'],
    ];

    /**
     * Timestamps left out of full created/deleted snapshots.
     *
     * @var list<string>
     */
    private const SNAPSHOT_SKIPPED = ['created_at', 'updated_at'];

    public function created(Model $model): void
    {
        $this->write($model, 'created', $this->snapshot($model));
    }

    public function updated(Model $model): void
    {
        $changes = $model->getChanges();
        unset($changes['updated_at']);

        // A bare touch() (or a save() that only bumped updated_at) is noise,
        // not a real change worth logging.
        if ($changes === []) {
            return;
        }

        // The `updated` event fires before syncOriginal(), so the raw
        // original still holds the pre-save values here.
        $oldValues = [];
        foreach (array_keys($changes) as $key) {
            $oldValues[$key] = $model->getRawOriginal($key);
        }

        // Hidden attributes (a User's password hash and remember_token) must
        // never be copied into a log readable by anyone holding
        // activity_log.view. The key stays, so the trail still shows that a
        // password was changed, without the value.
        $this->write($model, 'updated', $this->sanitize($model, $changes), $this->sanitize($model, $oldValues));
    }

    public function deleted(Model $model): void
    {
        $this->write($model, 'deleted', null, $this->snapshot($model));
    }

    /**
     * The model's full raw attribute set, minus timestamps, sanitized.
     *
     * @return array<string, mixed>
     */
    private function snapshot(Model $model): array
    {
        $attributes = $model->getAttributes();

        foreach (self::SNAPSHOT_SKIPPED as $key) {
            unset($attributes[$key]);
        }

        return $this->sanitize($model, $attributes);
    }

    /**
     * Redacts hidden and EXTRA_REDACTED keys (keeping the key) and makes
     * every remaining value JSON-safe.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function sanitize(Model $model, array $values): array
    {
        $redacted = array_merge($model->getHidden(), self::EXTRA_REDACTED[$model::class] ?? []);

        foreach ($values as $key => $value) {
            $values[$key] = in_array($key, $redacted, true) ? self::REDACTED : $this->jsonSafe($value);
        }

        return $values;
    }

    /**
     * Raw stored values are normally scalars already; anything else is
     * turned into a string (never into a float) and long strings are capped.
     */
    private function jsonSafe(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        } elseif ($value instanceof BackedEnum) {
            $value = (string) $value->value;
        } elseif ($value instanceof UnitEnum) {
            $value = $value->name;
        } elseif ($value instanceof Stringable) {
            $value = (string) $value;
        } elseif (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '';
        } elseif (! is_string($value)) {
            $value = '['.get_debug_type($value).']';
        }

        return mb_strlen($value) > self::MAX_STRING_LENGTH ? Str::limit($value, self::MAX_STRING_LENGTH) : $value;
    }

    /**
     * @param  array<string, mixed>|null  $changes
     * @param  array<string, mixed>|null  $oldValues
     */
    private function write(Model $model, string $action, ?array $changes = null, ?array $oldValues = null): void
    {
        ActivityLog::create([
            // Explicit 'web' guard - this app's convention, see
            // AuthenticatedSessionController's docblock on guard ambiguity.
            // Null means system/console (a seeder, an artisan command, or
            // any write made without an authenticated tenant user).
            'user_id' => Auth::guard('web')->id(),
            'action' => $action,
            'subject_type' => $model->getMorphClass(),
            'subject_id' => $model->getKey(),
            'description' => $this->description($model, $action),
            'changes' => $changes,
            'old_values' => $oldValues,
        ]);
    }

    /**
     * "Sale #12 created" for every model, plus the record's name for the
     * master-data models in NAMED_MODELS ("Item #5 (Rice 1kg) created"), so
     * an item or customer is recognisable without opening it. Capped to fit
     * activity_logs.description (VARCHAR 255) - an over-long value would
     * fail the insert on MySQL and with it the save being logged.
     */
    private function description(Model $model, string $action): string
    {
        $name = in_array($model::class, self::NAMED_MODELS, true)
            ? trim((string) $model->getAttribute('name'))
            : '';

        return $name === ''
            ? sprintf('%s #%s %s', class_basename($model), $model->getKey(), $action)
            : Str::limit(sprintf('%s #%s (%s) %s', class_basename($model), $model->getKey(), Str::limit($name, 150), $action), 250);
    }
}
