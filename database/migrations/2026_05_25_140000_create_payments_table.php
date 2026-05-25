<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Project payment ledger — the accountant's source of truth for what
     * each project still owes. One row per instalment / milestone payment.
     *
     *   - amount + currency are immutable once received (set when the
     *     payment is added; the accountant marks received_at when it lands)
     *   - received_at null  → instalment is still outstanding
     *   - received_at set   → collected; received_by_user_id audits who logged it
     *   - sort_order drives display order on the project detail page
     *
     * Project::financialStatus() derives "paid" from "all rows have
     * received_at set" — no separate column to keep in sync.
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('label', 120);
            $table->decimal('amount', 12, 2);
            $table->char('currency', 3)->default('OMR');
            $table->date('due_date')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->foreignId('received_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['project_id', 'sort_order']);
            $table->index('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
