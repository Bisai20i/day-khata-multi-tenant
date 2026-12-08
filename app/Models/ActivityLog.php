<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A single append-only audit-trail row, written exclusively by
 * ActivityLogObserver (see app/Providers/AppServiceProvider.php for which
 * models are observed). Nothing in the app should ever update or delete a
 * row here - read-only from the application's own perspective.
 */
#[Fillable(['user_id', 'action', 'subject_type', 'subject_id', 'description', 'changes'])]
class ActivityLog extends Model
{
    /**
     * No updated_at column exists (this is an append-only log), so Eloquent is
     * told not to write one. created_at is still stamped by Eloquent with
     * now() in the app timezone (Asia/Kathmandu); the migration's useCurrent()
     * default is only a fallback for a raw insert that omits it.
     */
    const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
        ];
    }

    /**
     * The actor who triggered this activity. Null means system/console
     * (e.g. a seeder or an artisan command run without an authenticated
     * tenant user).
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The model this activity happened to.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
