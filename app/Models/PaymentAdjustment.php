<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change-of-mind on top of a frozen Payment row. Refunds, discounts
 * applied after the fact, and accounting write-offs all live here so the
 * original payment row stays untouched (Phase 5's frozen-after-receipt
 * rule depends on this).
 *
 * Amount is always positive; the `type` enum decides whether it subtracts
 * from received (refund) or from billed (discount / write_off).
 */
class PaymentAdjustment extends Model
{
    public const UPDATED_AT = null;   // append-only, no updates expected

    protected $fillable = [
        'payment_id',
        'type',
        'amount',
        'reason',
        'created_by_user_id',
    ];

    protected $casts = [
        'amount'     => 'decimal:2',
        'created_at' => 'datetime',
    ];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Signed contribution to "received" total. Refunds subtract; discounts
     * and write-offs subtract from "billed", not "received", so they're
     * neutral here.
     */
    public function signedReceivedDelta(): float
    {
        return $this->type === 'refund' ? -1 * (float) $this->amount : 0.0;
    }

    /**
     * Signed contribution to "billed" total. Discounts and write-offs
     * subtract; refunds are neutral (they affect received, not billed).
     */
    public function signedBilledDelta(): float
    {
        return in_array($this->type, ['discount', 'write_off'], true)
            ? -1 * (float) $this->amount
            : 0.0;
    }
}
