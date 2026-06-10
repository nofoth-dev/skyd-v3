<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tsr extends Model
{
    // Legacy DB columns that nothing in the app actually reads:
    //   - `KPI`       : computed live now via FactorCalculator::kpiPoint,
    //                   the stored value is never the source of truth
    //   - `est_hours` : never written by any seeder or UI flow
    //   - `actual_hours` : informational only — the scheduler derives
    //                     actual finish times from K × LOD × area, not this
    // Kept in $fillable so the existing /tsr-page form still accepts them
    // (admins might be entering them for reference), but no code reads them
    // back. Don't add new behaviour that depends on these — extend
    // FactorCalculator or add a new column instead.
    protected $fillable = [
        'name',
        'description',
        'method',
        'kind',
        'parent_tsr_id',
        'order',
        'expect_hours',
        'actual_hours',
        'factor',
        'est_hours',
        'KPI',
        'case',
        // Days between coordination reminders. Read by the /coordination page
        // and the `coordination:notify-cycles` command — while a task built
        // from this TSR sits open awaiting an admin/PM decision, the bell
        // re-pings every `notification_cycle` days. Null = no reminder. The
        // column predates this feature (added 2026_05_18, previously unused).
        'notification_cycle',
    ];

    public function workflows(): HasMany
    {
        return $this->hasMany(Workflow::class);
    }

    /**
     * The main TSR this subtask TSR sits under. Null for main-kind TSRs.
     */
    public function parentTsr(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_tsr_id');
    }

    /**
     * Subtask TSRs registered under this main TSR.
     */
    public function subtaskTsrs(): HasMany
    {
        return $this->hasMany(self::class, 'parent_tsr_id')->where('kind', 'subtask');
    }

    /**
     * Engineers qualified to perform this TSR task type.
     * Empty list = open to anyone (no restriction).
     */
    public function eligibleUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tsr_user', 'tsr_id', 'user_id')->withTimestamps();
    }
}
