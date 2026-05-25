<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8 (MVP slice) — project-tied expenses.
 *
 * The payments domain tracks money IN (AR). This adds money OUT, but kept
 * deliberately small: project_id is required (no firm-wide overheads),
 * one category (`transport`) covers the firm's immediate need — fuel /
 * taxi / site-visit costs. Easy to extend the enum later if salary / supplier
 * categories become needed; harder to retrofit a P&L report so we hold off.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            // Start with a tight enum — only the categories the firm
            // actually books today. Adding more later is one ALTER TABLE.
            $table->enum('category', ['transport', 'other'])->default('transport');
            $table->decimal('amount', 12, 2);
            $table->char('currency', 3)->default('OMR');
            $table->date('paid_at');
            // Who got the money — usually the employee name (fuel reimbursement)
            // or vendor (parking fee receipt). Free-text on purpose; we're not
            // building a contacts module for an MVP.
            $table->string('paid_to', 120)->nullable();
            $table->string('reference_number', 80)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expenses');
    }
};
