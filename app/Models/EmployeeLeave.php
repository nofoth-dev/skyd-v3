<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * One per-employee off-day. Behaves exactly like a firm-wide Holiday but
 * affects only the assigned user's queue — TaskScheduler builds a
 * user-specific calendar that ORs the firm holidays with the user's leaves.
 *
 * Multi-day leaves (annual leave, sick week) are stored as N rows; the
 * admin/PM UI offers a range picker that explodes into individual rows on
 * submit. Keeps the per-user lookup at O(1) per date.
 */
class EmployeeLeave extends Model
{
    public const CACHE_KEY_PREFIX = 'app:employee-leaves:user:';

    protected $fillable = [
        'user_id',
        'date',
        'reason',
        'created_by_user_id',
    ];

    protected $casts = [
        'date' => 'date',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Invalidate the per-user leave cache on any write so the next
     * WorkingHoursCalendar::forUser() picks up the change.
     */
    protected static function booted(): void
    {
        $forget = function (self $row) {
            Cache::forget(self::CACHE_KEY_PREFIX . $row->user_id);
        };
        static::saved($forget);
        static::deleted($forget);
    }

    /**
     * Set of leave dates as 'Y-m-d' strings for a single user, cached forever
     * and invalidated by the model events above. Used by the calendar.
     */
    public static function dateSetFor(int $userId): array
    {
        return Cache::rememberForever(
            self::CACHE_KEY_PREFIX . $userId,
            fn () => self::query()
                ->where('user_id', $userId)
                ->pluck('date')
                ->map(fn ($d) => $d->format('Y-m-d'))
                ->all()
        );
    }
}
