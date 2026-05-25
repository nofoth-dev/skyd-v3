<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 4: adjustments on top of a payment row.
     *
     * Once a payment is `received_at` it's frozen (Phase 5 enforces this in
     * the controller). Any subsequent change — discount applied late,
     * refund, partial cheque bounce, accounting write-off — lives here as
     * its own row so the original receipt stays intact and the audit trail
     * tells the full story.
     *
     * Amounts are always positive; `type` tells you the direction:
     *   refund    : money sent back to the client (subtracts from received)
     *   discount  : after-the-fact reduction (subtracts from billed)
     *   write_off : forgiveness of an outstanding balance (clears AR)
     *
     * Project::paymentTotals() folds these into the running totals so
     * billed / received / balance stay correct.
     */
    public function up(): void
    {
        Schema::create('payment_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->enum('type', ['refund', 'discount', 'write_off']);
            $table->decimal('amount', 12, 2);   // always positive; type implies sign
            $table->text('reason');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index('payment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_adjustments');
    }
};
