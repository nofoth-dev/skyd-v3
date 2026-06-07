<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    protected $fillable = [
        'project_id',
        'label',
        'amount',
        'received_amount',     // partial-payment support; null = full received
        'currency',
        'payment_method',      // cash / bank / cheque / card / other
        'reference_number',    // wire ref, cheque number, txn id
        'receipt_number',      // receipt issued to client
        'vat_rate',            // percent, default 5 in Oman
        'due_date',
        'received_at',
        'received_by_user_id',
        'last_edited_by_user_id',
        'notes',
        'sort_order',
    ];

    protected $casts = [
        'amount'          => 'decimal:2',
        'received_amount' => 'decimal:2',
        'vat_rate'        => 'decimal:2',
        'due_date'        => 'date',
        'received_at'     => 'datetime',
        'sort_order'      => 'integer',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }

    public function isReceived(): bool
    {
        return $this->received_at !== null;
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(PaymentAdjustment::class)->orderBy('id');
    }

    /**
     * The amount the accountant actually collected (Phase 1's
     * received_amount column for partial payments). Falls back to `amount`
     * when null: the old behaviour was "marking received = received the
     * full instalment", so absent received_amount means full receipt.
     */
    public function effectiveReceivedAmount(): float
    {
        if ($this->received_at === null) {
            return 0.0;
        }
        return (float) ($this->received_amount ?? $this->amount);
    }

    /**
     * VAT-aware split: gross is what's on `amount` (assumed VAT-inclusive),
     * VAT is the embedded tax, net is what the firm actually keeps before
     * tax. Used by the portfolio totals + the VAT report.
     */
    public function vatBreakdown(): array
    {
        $gross = (float) $this->amount;
        $rate  = (float) ($this->vat_rate ?? 0);
        if ($rate <= 0) {
            return ['gross' => $gross, 'vat' => 0.0, 'net' => $gross];
        }
        // Treat `amount` as VAT-inclusive: net = gross / (1 + rate/100).
        $net = round($gross / (1 + $rate / 100), 2);
        $vat = round($gross - $net, 2);
        return ['gross' => $gross, 'vat' => $vat, 'net' => $net];
    }

    /**
     * Overdue when the due date has passed and we haven't received it yet.
     * Drives the "Overdue: N" portfolio card + AR aging buckets.
     */
    public function isOverdue(): bool
    {
        // Past due only once the due DAY has fully elapsed — an instalment due
        // today still has until end of day, so it isn't overdue yet. Keeps the
        // Overdue tile, the row badge and the AR aging buckets consistent (a
        // due-today row reads "Not yet due" with daysOverdue 0, not "overdue +0").
        return $this->due_date !== null
            && $this->received_at === null
            && $this->due_date->startOfDay()->lt(now()->startOfDay());
    }

    /**
     * Days past due for AR aging buckets. Negative when not yet due,
     * positive when overdue, null when not applicable (already received
     * or no due date).
     */
    public function daysOverdue(): ?int
    {
        if ($this->due_date === null || $this->received_at !== null) {
            return null;
        }
        // Day-granularity whole-day difference, so a same-day due date is 0
        // (not a truncated intraday fraction) and aligns with isOverdue().
        return (int) $this->due_date->startOfDay()->diffInDays(now()->startOfDay(), false);
    }
}
