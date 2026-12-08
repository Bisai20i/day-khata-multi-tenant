<?php

namespace App\Observers;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\Item;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * A single generic observer, attached to a fixed list of financial models in
 * AppServiceProvider::boot() - deliberately never touches any of those
 * models' own files (see AppServiceProvider's docblock for why).
 */
class ActivityLogObserver
{
    /**
     * Stored in place of a hidden attribute's value in a logged change set.
     */
    public const REDACTED = '[redacted]';

    /**
     * Models whose log description also carries their `name` attribute.
     * Deliberately limited to the master records whose creation is logged
     * by AppServiceProvider's created-only hooks, so every other model's
     * description stays exactly "Class #id action".
     *
     * @var list<class-string<Model>>
     */
    private const NAMED_MODELS = [Item::class, Customer::class];

    public function created(Model $model): void
    {
        $this->write($model, 'created');
    }

    public function updated(Model $model): void
    {
        $changes = $model->getChanges();
        unset($changes['updated_at']);

        // Hidden attributes (a User's password hash and remember_token) must
        // never be copied into a log readable by anyone holding
        // activity_log.view. The key stays, so the trail still shows that a
        // password was changed, without the value.
        foreach ($model->getHidden() as $hidden) {
            if (array_key_exists($hidden, $changes)) {
                $changes[$hidden] = self::REDACTED;
            }
        }

        // A bare touch() (or a save() that only bumped updated_at) is noise,
        // not a real change worth logging.
        if ($changes === []) {
            return;
        }

        $this->write($model, 'updated', $changes);
    }

    public function deleted(Model $model): void
    {
        $this->write($model, 'deleted');
    }

    /**
     * @param  array<string, mixed>|null  $changes
     */
    private function write(Model $model, string $action, ?array $changes = null): void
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
