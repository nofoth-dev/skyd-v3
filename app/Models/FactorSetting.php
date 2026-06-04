<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * Singleton overlay for the four-rule factor model (config/factors.php).
 *
 * Admins tune R1 Case / R2 Area / R3 LOD / R4 Priority + the KPI params from
 * the Rules page; the edited subset is stored here as a JSON payload. The
 * config file remains the immutable default — {@see App\Services\FactorRegistry}
 * deep-merges this payload over it at boot and pushes the result into runtime
 * config, so FactorCalculator and the Blade views see the override transparently.
 *
 * Only one row ever exists (id = 1, via updateOrCreate). Writes invalidate the
 * resolved-factors cache exactly like {@see Holiday} invalidates its date set.
 */
class FactorSetting extends Model
{
    public const CACHE_KEY = 'app:factors:resolved';

    protected $fillable = [
        'payload',
        'updated_by_user_id',
    ];

    protected $casts = [
        'payload' => 'array',
    ];

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    /**
     * Invalidate the resolved-factors cache on any write so the next
     * FactorRegistry::resolved() rebuilds from the new payload.
     */
    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    /**
     * The single overlay row — there's only ever one. Returns an unsaved
     * instance when none exists yet. We treat "the first (and only) row" as the
     * singleton rather than keying on id = 1: `id` isn't fillable, so an
     * id-keyed updateOrCreate would auto-assign a different id and silently spawn
     * duplicate rows.
     */
    public static function current(): self
    {
        return self::query()->first() ?? new self();
    }
}
