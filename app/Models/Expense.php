<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money OUT for a project — fuel, taxi, site-visit costs etc. Mirrors
 * Payment in structure but lives on its own table because the semantics
 * are different (no receipt / partial / VAT-inclusive / frozen rule).
 *
 * project_id is required at the model level: the MVP only tracks
 * project-tied expenses. Firm-wide overheads (rent, payroll) are a future
 * extension that would relax the FK to nullable.
 */
class Expense extends Model
{
    protected $fillable = [
        'project_id',
        'category',
        'amount',
        'currency',
        'paid_at',
        'paid_to',
        'reference_number',
        'notes',
        'created_by_user_id',
    ];

    protected $casts = [
        'amount'  => 'decimal:2',
        'paid_at' => 'date',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
