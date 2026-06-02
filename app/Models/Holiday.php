<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * One firm-wide off-day. The scheduler treats holidays exactly like
 * weekend days — P/Q/S/T never tick during them, so engineers don't
 * appear late for tasks that span an Eid week.
 *
 * Multi-day holidays (Eid, National Day weekend) are stored as N rows;
 * the admin UI offers a range picker that explodes into individual rows
 * on submit. Keeps the lookup at O(1) per date.
 */
class Holiday extends Model
{
    public const CACHE_KEY = 'app:holidays:set';

    protected $fillable = [
        'date',
        'name',
        'created_by_user_id',
    ];

    protected $casts = [
        'date' => 'date',
    ];

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Invalidate the holiday set cache on any write so the next
     * WorkingHoursCalendar::fromConfig() picks up the change.
     */
    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    /**
     * Set of holiday dates as 'Y-m-d' strings, cached forever and
     * invalidated by the model events above. Used by the calendar.
     */
    public static function dateSet(): array
    {
        return Cache::rememberForever(
            self::CACHE_KEY,
            fn () => self::query()->pluck('date')->map(fn ($d) => $d->format('Y-m-d'))->all()
        );
    }
}
